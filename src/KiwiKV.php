<?php

declare(strict_types=1);

namespace KiwiKV;

/**
 * A client for one kiwikv API key (kiwi_…, from the dashboard).
 *
 *     $kv = new KiwiKV\KiwiKV(getenv('KIWI_KEY'));
 *     $kv->put('greeting', 'Hello');
 *     $kv->get('greeting'); // "Hello"
 *
 * Refusals throw KiwiError; a call that got no answer throws NetworkError.
 */
final class KiwiKV
{
    public const VERSION = '0.1.1';
    public const DEFAULT_BASE_URL = 'https://api.kiwikv.my.id';

    public readonly string $baseUrl;
    private readonly Http $http;

    /** @param int $timeout Seconds to wait for a connection, or for more of an answer. */
    public function __construct(
        #[\SensitiveParameter]
        private readonly string $apiKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly int $timeout = 30,
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('apiKey is required (an API key from the dashboard, kiwi_…)');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->http = new Http($this->baseUrl, $timeout);
    }

    /** Leaves the API key out of var_dump. */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'timeout' => $this->timeout];
    }

    /**
     * One API call; answers the response as it came, errors included.
     *
     * @param array<string, string> $headers
     */
    public function request(string $method, string $path, ?string $body = null, array $headers = []): Response
    {
        // Without the "/", the path could change the host the key goes to.
        return $this->send($method, str_starts_with($path, '/') ? $path : "/$path", $headers, $body);
    }

    /**
     * The newest value (or an older $version); null when the key doesn't exist.
     *
     * JSON is decoded (objects as arrays), anything else is a string.
     *
     * @param string $as "auto" (by the value's content type), "json", or "text" for the value as it was saved.
     */
    public function get(string $key, ?string $version = null, string $as = 'auto'): mixed
    {
        return $this->getEntry($key, $version, $as)?->value;
    }

    /** The value with its version id, time and expiry; null when the key doesn't exist. */
    public function getEntry(string $key, ?string $version = null, string $as = 'auto'): ?Entry
    {
        if (!in_array($as, ['auto', 'json', 'text'], true)) {
            throw new \InvalidArgumentException('as must be "auto", "json" or "text"');
        }
        $res = $this->send('GET', self::keyPath($key) . self::query(['version' => $version]));
        if ($res->status === 404) {
            return null;
        }
        self::check($res);
        $json = $as === 'json' || ($as === 'auto' && preg_match('/\bjson\b/i', $res->header('Content-Type') ?? ''));

        return new Entry($json ? self::decode($res->body) : $res->body, ...self::info($res));
    }

    /** Whether the key exists, without downloading it. */
    public function has(string $key): bool
    {
        $res = $this->send('HEAD', self::keyPath($key));
        if ($res->status === 404) {
            return false;
        }
        self::check($res);

        return true;
    }

    /**
     * Saves a new version.
     *
     * Strings are saved as text (or as binary when they aren't UTF-8), open
     * files as binary, and anything else as JSON.
     *
     * @param mixed                       $value
     * @param string|null                 $ifMatch     Save only if this version is still the newest (compare-and-swap).
     * @param bool                        $onlyIfNew   Save only if the key doesn't exist yet.
     * @param int|null                    $expiresIn   Seconds until the value expires.
     * @param int|\DateTimeInterface|null $expiresAt   When it expires: Unix seconds or a date.
     * @param int|string|null             $maxVersions How many versions this key keeps (1 to your plan's ceiling), or "default".
     */
    public function put(
        string $key,
        mixed $value,
        ?string $ifMatch = null,
        bool $onlyIfNew = false,
        ?int $expiresIn = null,
        int|\DateTimeInterface|null $expiresAt = null,
        int|string|null $maxVersions = null,
        ?string $contentType = null,
    ): VersionInfo {
        $path = self::keyPath($key);
        $size = null;
        if (is_string($value)) {
            $type = preg_match('//u', $value) ? 'text/plain; charset=utf-8' : 'application/octet-stream';
        } elseif (is_resource($value)) {
            $type = 'application/octet-stream';
            $size = self::sizeLeft($value);
            if (!$size) { // a pipe or socket (its size isn't known ahead), or nothing left to read
                $value = (string) stream_get_contents($value);
            }
        } else {
            $type = 'application/json';
            $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }
        $headers = ['Content-Type' => $contentType ?? $type] + self::conditions($ifMatch, $expiresIn, $expiresAt);
        if ($onlyIfNew) {
            $headers['If-None-Match'] = '*';
        }
        if ($maxVersions !== null) {
            $headers['Kiwi-Max-Versions'] = (string) $maxVersions;
        }

        return new VersionInfo(...self::info(self::check($this->send('PUT', $path, $headers, $value, $size))));
    }

    /** Deletes the key. Its versions stay for 30 days and can be read or restored. */
    public function delete(string $key): void
    {
        $res = $this->send('DELETE', self::keyPath($key));
        if ($res->status !== 404) {
            self::check($res);
        }
    }

    /** Adds $by (may be negative) to a counter and answers the new total. */
    public function incr(
        string $key,
        int $by = 1,
        ?string $ifMatch = null,
        ?int $expiresIn = null,
        int|\DateTimeInterface|null $expiresAt = null,
    ): int {
        $headers = ['Content-Type' => 'text/plain; charset=utf-8'] + self::conditions($ifMatch, $expiresIn, $expiresAt);

        return (int) trim(self::check($this->send('POST', self::keyPath($key) . '/incr', $headers, (string) $by))->body);
    }

    /**
     * The key's versions, newest first, deletes included.
     *
     * @return list<Version>
     */
    public function versions(string $key): array
    {
        $raw = self::decode(self::check($this->send('GET', self::keyPath($key) . '/versions'))->body);

        return array_map(static fn (array $v) => new Version($v['VersionID'], $v['LastModified'], $v['IsDeleteMarker'], $v['Size']), $raw);
    }

    /** Puts an older version back as the newest (works on a deleted key too). */
    public function restore(string $key, string $versionId): VersionInfo
    {
        $old = $this->getEntry($key, $versionId, 'text') ?? throw new KiwiError(404, "no version $versionId of $key");
        $newest = $this->versions($key)[0] ?? null;
        $live = $newest !== null && !$newest->isDeleteMarker;

        return $this->put($key, $old->value, ifMatch: $live ? $newest->versionId : null, onlyIfNew: !$live, contentType: $old->contentType);
    }

    /** One page of live keys, sorted. Pass the page's cursor for the next one. */
    public function list(string $prefix = '', ?int $limit = null, ?string $cursor = null): ListPage
    {
        $res = self::check($this->send('GET', '/kv' . self::query(['prefix' => $prefix, 'limit' => $limit, 'cursor' => $cursor])));
        $raw = self::decode($res->body);

        return new ListPage(
            array_map(static fn (array $k) => new KeyListing($k['Key'], $k['Size'], $k['LastModified'], $k['VersionID']), $raw['keys']),
            $raw['cursor'] ?? null,
        );
    }

    /**
     * Every live key (with a prefix, if given), page after page.
     *
     * @return \Generator<int, KeyListing>
     */
    public function keys(string $prefix = '', ?int $pageSize = null): \Generator
    {
        $cursor = null;
        do {
            $page = $this->list($prefix, $pageSize, $cursor);
            foreach ($page->keys as $key) {
                yield $key;
            }
            $cursor = $page->cursor;
        } while ($cursor);
    }

    /**
     * Your plan and this month's usage against it.
     *
     * @return array<string, mixed>
     */
    public function usage(): array
    {
        return self::decode(self::check($this->send('GET', '/usage'))->body);
    }

    /**
     * For an AI agent or script without a key: asks for one with an approve link.
     *
     * $onCode gets the link to show your person; this answers with a client
     * using the approved key, or throws if they deny or it expires.
     *
     * @param callable(ConnectRequest): mixed $onCode
     */
    public static function connect(
        callable $onCode,
        ?string $name = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeout = 30,
    ): Connected {
        $http = new Http(rtrim($baseUrl, '/'), $timeout);
        $post = static fn (string $path, array $payload) => $http->send(
            'POST',
            $path,
            ['Content-Type' => 'application/json'],
            json_encode((object) $payload, JSON_THROW_ON_ERROR),
        );
        $start = $post('/agent/connect', $name === null ? [] : ['name' => $name]);
        if ($start->status !== 201) {
            throw self::refusal($start);
        }
        $s = self::decode($start->body);
        $onCode(new ConnectRequest($s['code'], $s['url'], $s['expiresIn']));
        $wait = $s['interval'];
        $deadline = time() + $s['expiresIn'] + 60;
        while (time() < $deadline) {
            sleep($wait);
            $res = $post('/agent/token', ['token' => $s['token']]);
            if ($res->status === 200) {
                $k = self::decode($res->body);

                return new Connected(new self($k['apiKey'], $baseUrl, $timeout), $k['apiKey'], $k['keyId'], $k['namespace'], $k['readOnly']);
            }
            if ($res->status === 429) {
                ++$wait;
            } elseif ($res->status !== 202) {
                throw self::refusal($res);
            }
        }

        throw new KiwiError(410, 'the approve code expired');
    }

    /** @param string|resource|null $body */
    private function send(string $method, string $path, array $headers = [], mixed $body = null, ?int $size = null): Response
    {
        $headers = array_filter($headers, static fn (string $name) => strcasecmp($name, 'Authorization') !== 0, ARRAY_FILTER_USE_KEY);

        return $this->http->send($method, $path, $headers + ['Authorization' => "Bearer $this->apiKey"], $body, $size);
    }

    private static function keyPath(string $key): string
    {
        // "." and ".." would be read as folders in the address.
        if (in_array($key, ['', '.', '..'], true) || str_contains($key, '/') || strlen($key) > 512) {
            throw new \InvalidArgumentException('key must be 1 to 512 bytes, without "/", and not "." or ".."');
        }

        return '/kv/' . rawurlencode($key);
    }

    private static function query(array $params): string
    {
        $q = http_build_query(array_filter($params, static fn ($v) => $v !== null && $v !== '' && $v !== 0));

        return $q === '' ? '' : "?$q";
    }

    /** @return array<string, string> */
    private static function conditions(?string $ifMatch, ?int $expiresIn, int|\DateTimeInterface|null $expiresAt): array
    {
        return array_filter([
            'If-Match' => (string) $ifMatch,
            'Kiwi-Expires-In' => (string) $expiresIn,
            'Kiwi-Expires-At' => (string) ($expiresAt instanceof \DateTimeInterface ? $expiresAt->getTimestamp() : $expiresAt),
        ], static fn (string $v) => $v !== '');
    }

    /** @param resource $file Bytes left to read, or null when it can't tell. */
    private static function sizeLeft($file): ?int
    {
        if (!stream_get_meta_data($file)['seekable']) {
            return null;
        }
        $at = ftell($file);
        if ($at === false || fseek($file, 0, SEEK_END) !== 0) {
            return null;
        }
        $end = ftell($file);
        fseek($file, $at);

        return $end === false ? null : max(0, $end - $at);
    }

    private static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{versionId: string, updatedAt: ?string, contentType: ?string, expiresAt: ?int} */
    private static function info(Response $res): array
    {
        $expires = $res->header('Kiwi-Expires-At');

        return [
            'versionId' => $res->header('X-Version-Id') ?? str_replace('"', '', $res->header('ETag') ?? ''),
            'updatedAt' => $res->header('X-Updated-At'),
            'contentType' => $res->header('Content-Type'),
            'expiresAt' => $expires !== null && ctype_digit($expires) ? (int) $expires : null,
        ];
    }

    private static function check(Response $res): Response
    {
        return $res->ok() ? $res : throw self::refusal($res);
    }

    private static function refusal(Response $res): KiwiError
    {
        $text = trim($res->body);
        if (str_contains($res->header('Content-Type') ?? '', 'json')) {
            $answer = json_decode($text, true);
            $reason = is_array($answer) ? $answer['message'] ?? $answer['status'] ?? null : null;
            $text = is_string($reason) ? $reason : $text;
        }
        $wait = $res->header('Retry-After');

        return new KiwiError($res->status, $text, $wait !== null && ctype_digit($wait) ? (int) $wait : null);
    }
}
