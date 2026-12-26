<?php

declare(strict_types=1);

namespace KiwiKV\Tests;

use KiwiKV\KiwiError;
use KiwiKV\KiwiKV;
use PHPUnit\Framework\TestCase;

/**
 * The client against a running service. Skipped unless KIWI_KEY and KIWI_URL
 * are set. It writes and deletes keys starting with "sdk-test-".
 */
final class ServiceTest extends TestCase
{
    private KiwiKV $kv;
    private string $p;

    protected function setUp(): void
    {
        if (!getenv('KIWI_KEY') || !getenv('KIWI_URL')) {
            self::markTestSkipped('set KIWI_KEY and KIWI_URL to run');
        }
        $this->kv = new KiwiKV(getenv('KIWI_KEY'), getenv('KIWI_URL'));
        $this->p = 'sdk-test-' . bin2hex(random_bytes(4)) . '.';
    }

    protected function tearDown(): void
    {
        if (isset($this->kv)) {
            foreach (iterator_to_array($this->kv->keys($this->p)) as $k) {
                $this->kv->delete($k->key);
            }
        }
    }

    private function refusedWith(callable $call): int
    {
        try {
            $call();
        } catch (KiwiError $e) {
            return $e->status;
        }
        self::fail('expected a KiwiError');
    }

    public function testValues(): void
    {
        [$kv, $p] = [$this->kv, $this->p];
        $saved = $kv->put($p . 'text', 'héllo');
        $entry = $kv->getEntry($p . 'text');
        self::assertSame(['héllo', $saved->versionId], [$entry->value, $entry->versionId]);
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        foreach (['json' => ['name' => 'Budi', 'n' => [1, 2.5, null, true]], 'list' => [], 'bin' => $bytes, 'empty' => '', 'big' => random_bytes(1_000_000)] as $name => $value) {
            $kv->put($p . $name, $value);
            self::assertSame($value, $kv->get($p . $name));
        }
        $odd = $p . 'user:1 é?#%+& 😀';
        $kv->put($odd, 'odd');
        self::assertSame('odd', $kv->get($odd));
        self::assertTrue($kv->has($odd));
        self::assertContains($odd, array_map(static fn ($k) => $k->key, iterator_to_array($kv->keys($p))));
        self::assertNull($kv->get($p . 'missing'));
        self::assertFalse($kv->has($p . 'missing'));
        $kv->delete($p . 'missing');
        $file = tmpfile();
        fwrite($file, str_repeat('x', 400_000));
        rewind($file);
        $kv->put($p . 'file', $file);
        self::assertSame(400_000, strlen($kv->get($p . 'file')));
    }

    public function testVersions(): void
    {
        [$kv, $doc] = [$this->kv, $this->p . 'doc'];
        $v1 = $kv->put($doc, 'one');
        self::assertSame(412, $this->refusedWith(fn () => $kv->put($doc, 'x', onlyIfNew: true)));
        $v2 = $kv->put($doc, 'two', ifMatch: $v1->versionId);
        self::assertSame(412, $this->refusedWith(fn () => $kv->put($doc, 'stale', ifMatch: $v1->versionId)));
        self::assertSame([$v2->versionId, $v1->versionId], array_map(static fn ($v) => $v->versionId, $kv->versions($doc)));
        self::assertSame('one', $kv->get($doc, version: $v1->versionId));
        self::assertSame([], $kv->versions($this->p . 'never'));
        $kv->restore($doc, $v1->versionId);
        self::assertSame('one', $kv->get($doc));
        $kv->delete($doc);
        self::assertNull($kv->get($doc));
        self::assertTrue($kv->versions($doc)[0]->isDeleteMarker);
        $kv->restore($doc, $v2->versionId);
        self::assertSame('two', $kv->get($doc));
    }

    public function testExpiryAndCounters(): void
    {
        [$kv, $p] = [$this->kv, $this->p];
        self::assertGreaterThan(time(), $kv->put($p . 'tmp', 't', expiresIn: 3600)->expiresAt);
        $kv->put($p . 'gone', 't', expiresIn: 1);
        sleep(2);
        self::assertNull($kv->get($p . 'gone'));
        self::assertSame([1, 6, 4], [$kv->incr($p . 'n'), $kv->incr($p . 'n', 5), $kv->incr($p . 'n', -2)]);
        self::assertSame(4, $kv->incr($p . 'n', 0));
        $kv->put($p . 'word', 'abc');
        self::assertSame(409, $this->refusedWith(fn () => $kv->incr($p . 'word')));
    }

    public function testListingUsageAndRefusals(): void
    {
        [$kv, $p] = [$this->kv, $this->p];
        foreach (['a.1', 'a.2', 'a.3', 'b.1'] as $k) {
            $kv->put($p . $k, $k);
        }
        $names = static fn (iterable $keys) => array_map(static fn ($k) => $k->key, [...$keys]);
        $page = $kv->list($p . 'a.', limit: 2);
        self::assertSame([$p . 'a.1', $p . 'a.2'], $names($page->keys));
        self::assertNotNull($page->cursor);
        self::assertSame([$p . 'a.1', $p . 'a.2', $p . 'a.3'], $names($kv->keys($p . 'a.', pageSize: 2)));
        self::assertArrayHasKey('plan', $kv->usage());
        self::assertSame(401, $this->refusedWith(fn () => (new KiwiKV('kiwi_nope', getenv('KIWI_URL')))->get('a')));
    }
}
