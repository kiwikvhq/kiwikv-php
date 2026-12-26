<?php

declare(strict_types=1);

namespace KiwiKV\Tests;

use KiwiKV\KiwiError;
use KiwiKV\KiwiKV;
use KiwiKV\NetworkError;
use PHPUnit\Framework\TestCase;

/** Checks what the client sends and how it reads answers, against a local fake server. */
final class ClientTest extends TestCase
{
    private const TEXT = ['Content-Type' => 'text/plain; charset=utf-8'];
    private const JSON = ['Content-Type' => 'application/json'];

    private static FakeServer $fake;
    private KiwiKV $kv;

    public static function setUpBeforeClass(): void
    {
        self::$fake = new FakeServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$fake->stop();
    }

    protected function setUp(): void
    {
        $this->kv = new KiwiKV('kiwi_test', self::$fake->url . '/');
    }

    private function refusal(callable $call): KiwiError
    {
        try {
            $call();
        } catch (KiwiError $e) {
            return $e;
        }
        self::fail('expected a KiwiError');
    }

    public function testReadsByContentType(): void
    {
        self::$fake->answer([200, self::JSON + ['X-Version-Id' => 'v1', 'X-Updated-At' => '2026-01-01T00:00:00Z'], '{"a":"é"}']);
        self::assertSame(['a' => 'é'], $this->kv->get('k'));
        self::assertSame('{"a":"é"}', $this->kv->get('k', as: 'text'));
        $entry = $this->kv->getEntry('k', version: 'v 1');
        self::assertSame(['v1', '2026-01-01T00:00:00Z', null], [$entry->versionId, $entry->updatedAt, $entry->expiresAt]);
        self::assertSame('/kv/k?version=v+1', self::$fake->calls()[2]['path']);
        self::assertSame('Bearer kiwi_test', self::$fake->calls()[0]['headers']['authorization']);

        self::$fake->answer([200, ['Content-Type' => 'image/png', 'ETag' => '"v3"', 'Kiwi-Expires-At' => '2000000000'], "\x00\xff"]);
        $entry = $this->kv->getEntry('k');
        self::assertSame(["\x00\xff", 'v3', 2000000000], [$entry->value, $entry->versionId, $entry->expiresAt]);
        self::assertTrue($this->kv->has('k'));

        self::$fake->answer([404, [], 'not found']);
        self::assertNull($this->kv->get('k'));
        self::assertNull($this->kv->getEntry('k'));
        self::assertFalse($this->kv->has('k'));
        self::assertSame('HEAD', self::$fake->calls()[2]['method']);
    }

    public function testEscapesKeys(): void
    {
        self::$fake->answer([200, self::TEXT, 'x']);
        $this->kv->get('user:1 é?#%+&');
        self::assertSame('/kv/user%3A1%20%C3%A9%3F%23%25%2B%26', self::$fake->calls()[0]['path']);
        foreach (['', 'a/b', '.', '..', str_repeat('é', 257)] as $bad) {
            try {
                $this->kv->get($bad);
                self::fail("took the key $bad");
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertCount(1, self::$fake->calls());
    }

    public function testSendsOptionsAsHeaders(): void
    {
        self::$fake->answer([200, ['X-Version-Id' => 'v2', 'Kiwi-Expires-At' => '2000000000'], '']);
        $saved = $this->kv->put('k', 'text', ifMatch: 'v1', expiresIn: 60, maxVersions: 3);
        self::assertSame(['v2', 2000000000], [$saved->versionId, $saved->expiresAt]);
        $this->kv->put('k', ['n' => 1, 's' => 'é/'], onlyIfNew: true, expiresAt: new \DateTimeImmutable('@2000000000'));
        $this->kv->put('k', "\x01\xff");

        [$one, $two, $three] = self::$fake->calls();
        self::assertSame(['PUT', 'text'], [$one['method'], $one['body']]);
        self::assertSame('text/plain; charset=utf-8', $one['headers']['content-type']);
        self::assertSame(['v1', '60', '3'], [$one['headers']['if-match'], $one['headers']['kiwi-expires-in'], $one['headers']['kiwi-max-versions']]);
        self::assertArrayNotHasKey('if-none-match', $one['headers']);
        self::assertSame('{"n":1,"s":"é/"}', $two['body']);
        self::assertSame(['application/json', '*', '2000000000'], [$two['headers']['content-type'], $two['headers']['if-none-match'], $two['headers']['kiwi-expires-at']]);
        self::assertSame(["\x01\xff", 'application/octet-stream'], [$three['body'], $three['headers']['content-type']]);

        self::$fake->answer([200, [], '']);
        foreach ([[null, 'null'], [true, 'true'], [1.0, '1.0'], [[], '[]'], [(object) [], '{}'], ['', '']] as [$value, $sent]) {
            $this->kv->put('k', $value);
            $calls = self::$fake->calls();
            self::assertSame($sent, end($calls)['body']);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->kv->put('k', 'v', contentType: "text/plain\r\nX-Bad: 1");
    }

    public function testSendsFiles(): void
    {
        self::$fake->answer([200, [], '']);
        $file = tmpfile();
        fwrite($file, 'skip' . str_repeat('x', 300_000));
        fseek($file, 4);
        $this->kv->put('f', $file, contentType: 'image/png');
        $pipe = popen('printf piped', 'r');
        $this->kv->put('f', $pipe);
        pclose($pipe);
        $this->kv->put('f', $file); // nothing left to read
        [$one, $two, $three] = self::$fake->calls();
        self::assertSame(['300000', 'image/png', 300_000], [$one['headers']['content-length'], $one['headers']['content-type'], strlen(rtrim($one['body'], 'x') . $one['body'])]);
        self::assertSame('piped', $two['body']);
        self::assertSame(0, strlen($three['body']));
    }

    public function testRefusalsThrowKiwiError(): void
    {
        self::$fake->answer(
            [412, self::TEXT, "version changed\n"],
            [403, self::JSON, '{"status":"denied","message":"read-only key"}'],
            [429, ['Retry-After' => '7'], 'slow down'],
            [401, [], ''],
        );
        $e = $this->refusal(fn () => $this->kv->put('k', 'v', ifMatch: 'old'));
        self::assertSame([412, 'version changed', true], [$e->status, $e->getMessage(), $e->isConflict()]);
        $e = $this->refusal(fn () => $this->kv->delete('k'));
        self::assertSame(['read-only key', true], [$e->getMessage(), $e->isReadOnly()]);
        $e = $this->refusal(fn () => $this->kv->usage());
        self::assertSame([true, 7], [$e->isRateLimited(), $e->retryAfter]);
        self::assertSame(401, $this->refusal(fn () => $this->kv->has('k'))->status);
        $this->expectException(\InvalidArgumentException::class);
        new KiwiKV('');
    }

    public function testCountsVersionsAndPages(): void
    {
        self::$fake->answer([200, self::TEXT, "6\n"]);
        self::assertSame(6, $this->kv->incr('n', 5));
        self::assertSame(['POST', '/kv/n/incr', '5'], array_values(array_diff_key(self::$fake->calls()[0], ['headers' => 0])));

        self::$fake->answer([200, self::JSON, '[{"VersionID":"v2","LastModified":"2026-01-02","IsDeleteMarker":false,"Size":3}]']);
        self::assertSame('v2', $this->kv->versions('doc')[0]->versionId);

        $page = static fn (string $key, ?string $cursor) => [200, self::JSON, json_encode(['keys' => [['Key' => $key, 'Size' => 1, 'LastModified' => 't', 'VersionID' => 'v']], 'cursor' => $cursor])];
        self::$fake->answer($page('a', 'c1'), $page('b', null));
        $keys = iterator_to_array($this->kv->keys('p', pageSize: 1));
        self::assertSame(['a', 'b'], array_map(static fn ($k) => $k->key, $keys));
        self::assertSame('/kv?prefix=p&limit=1&cursor=c1', self::$fake->calls()[1]['path']);
    }

    public function testConnectsAnAgentOnceApproved(): void
    {
        self::$fake->answer(
            [201, self::JSON, '{"code":"ABCD-1234","url":"https://kv.test/connect","token":"t","expiresIn":600,"interval":0}'],
            [202, self::JSON, '{}'],
            [200, self::JSON, '{"apiKey":"kiwi_new","keyId":"k1","namespace":"default","readOnly":false}'],
        );
        $seen = [];
        $got = KiwiKV::connect(function ($r) use (&$seen) { $seen[] = $r->code; }, name: 'bot', baseUrl: self::$fake->url);
        self::assertSame(['ABCD-1234'], $seen);
        self::assertSame(['kiwi_new', 'k1', false], [$got->apiKey, $got->keyId, $got->readOnly]);
        self::assertSame(['{"name":"bot"}', '{"token":"t"}', '{"token":"t"}'], array_column(self::$fake->calls(), 'body'));
        self::assertStringNotContainsString('kiwi_new', print_r($got->client, true));
    }

    public function testOtherCallsStayOnTheSameHost(): void
    {
        self::$fake->answer([200, self::TEXT, 'x']);
        foreach (['/usage', 'usage', '@other.test/x', '.other.test/x'] as $path) {
            self::assertSame(200, $this->kv->request('GET', $path)->status);
        }
        self::assertSame(['/usage', '/usage', '/@other.test/x', '/.other.test/x'], array_column(self::$fake->calls(), 'path'));
    }

    public function testNoAnswerIsANetworkError(): void
    {
        $this->expectException(NetworkError::class);
        (new KiwiKV('kiwi_test', 'http://127.0.0.1:1'))->get('k');
    }
}
