# kiwikv for PHP

A small client for [kiwikv](https://kiwikv.my.id), a key-value store with version history: every save is kept as a version you can read or restore, with expiring keys, counters and compare-and-swap.

PHP 8.1 or newer with the curl extension. No other dependencies.

```sh
composer config repositories.kiwikv vcs https://github.com/kiwikvhq/kiwikv-php
composer require kiwikv/kiwikv
```

The package isn't on Packagist yet, so the first line tells Composer where it is.

```php
use KiwiKV\KiwiKV;

$kv = new KiwiKV(getenv('KIWI_KEY')); // a key from https://kiwikv.my.id/dashboard

$kv->put('greeting', 'Hello');
$kv->get('greeting'); // "Hello"

$kv->put('user:1', ['name' => 'Budi']); // arrays and objects are stored as JSON
$kv->get('user:1'); // ['name' => 'Budi']
```

## Saving

```php
$v = $kv->put('doc', 'first draft'); // versionId, updatedAt, contentType, expiresAt
$kv->put('doc', 'second', ifMatch: $v->versionId); // only if nobody saved since (compare-and-swap)
$kv->put('lock', 'me', onlyIfNew: true); // only if the key doesn't exist
$kv->put('session', 'abc', expiresIn: 3600); // gone in an hour
$kv->put('photo', fopen('photo.png', 'rb'), contentType: 'image/png');
```

Strings are saved as text (or as binary when they aren't UTF-8), open files as binary, and anything else as JSON. An empty array is saved as `[]`; use `(object) []` for `{}`.

## Reading

```php
$kv->get('doc'); // the value, or null if there's no such key
$kv->get('doc', as: 'text'); // as it was saved, without decoding JSON
$kv->getEntry('doc'); // value, versionId, updatedAt, contentType, expiresAt
$kv->has('doc'); // true or false, without downloading
```

JSON values come back decoded, with objects as arrays. Everything else is a string.

## Versions

```php
$versions = $kv->versions('doc'); // newest first, deletes included
$kv->get('doc', version: $versions[1]->versionId);
$kv->restore('doc', $versions[1]->versionId); // puts it back as the newest
$kv->delete('doc'); // versions stay for 30 days, so restore still works
```

## Counters

```php
$kv->incr('page.views'); // 1
$kv->incr('page.views', 10); // 11
$kv->incr('stock', -1);
```

Concurrent calls never lose a count.

## Listing

```php
$page = $kv->list('user:', limit: 100); // keys, cursor
$more = $kv->list('user:', cursor: $page->cursor);

foreach ($kv->keys('user:') as $k) {
    echo $k->key, ' ', $k->size, "\n";
}
```

## Usage

```php
$kv->usage(); // an array: your plan and this month's requests, downloads and storage
```

## Errors

Refusals throw `KiwiError` with the `status` and the reason:

```php
use KiwiKV\KiwiError;

try {
    $kv->put('doc', 'x', ifMatch: $oldVersion);
} catch (KiwiError $e) {
    if ($e->isConflict()) {
        // someone saved first: read again and retry
    }
    if ($e->isRateLimited()) {
        // wait $e->retryAfter seconds
    }
}
```

A read-only key gets `isReadOnly()` (403) on every write. When there's no answer at all (no network, or a timeout), you get `KiwiKV\NetworkError`.

## Laravel

Register one client in a service provider, then ask for `KiwiKV` wherever you need it:

```php
$this->app->singleton(KiwiKV::class, fn () => new KiwiKV(config('services.kiwikv.key')));
```

## AI agents without a key

An agent or script can ask its person for a key with an approve link:

```php
$got = KiwiKV::connect(
    fn ($r) => print("Open $r->url and approve code $r->code\n"),
    name: 'My agent',
);
// save $got->apiKey for next time
$got->client->put('hello', 'from the agent');
```

The person signs in, checks the code and presses Approve; `connect` then answers with a working client. It throws if they deny or the code expires (10 minutes).

## Options

```php
new KiwiKV(
    'kiwi_…',
    baseUrl: 'https://api.kiwikv.my.id', // the default
    timeout: 30, // seconds to wait for the server
);
```

`$kv->request($method, $path, $body, $headers)` sends any other call with your key and returns the raw response.

Docs: https://kiwikv.my.id/docs · API reference: https://kiwikv.my.id/api-reference

## Example

[examples/queue.php](examples/queue.php): queue numbers for a shop counter that start over every day.

## Development

```sh
composer install
composer test
```

The tests use a small fake server. With `KIWI_KEY` and `KIWI_URL` set they also run against that service, writing and deleting keys that start with `sdk-test-`.

Bugs and ideas: https://github.com/kiwikvhq/kiwikv-php/issues

## Releasing

1. Change `KiwiKV::VERSION`.
2. Tag the commit (`v0.1.0`): Composer takes the version from the tag.
3. For Packagist: submit the repository's address once at https://packagist.org/packages/submit.

## License

MIT
