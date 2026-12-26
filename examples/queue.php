<?php

// Queue numbers for a shop counter: a new number per visitor, starting over
// every day.
//
//     KIWI_KEY=kiwi_… php examples/queue.php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use KiwiKV\KiwiKV;

$kv = new KiwiKV(getenv('KIWI_KEY') ?: exit("Set KIWI_KEY\n"), getenv('KIWI_URL') ?: KiwiKV::DEFAULT_BASE_URL);

$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
$counter = 'example.queue.' . $today->format('Y-m-d');

foreach (['Sari', 'Budi', 'Wati'] as $name) {
    // Two people pressing the button at once never get the same number.
    $number = $kv->incr($counter, expiresAt: $today->modify('+1 day'));
    $kv->put("$counter.$number", ['name' => $name, 'at' => date(DATE_ATOM)], expiresAt: $today->modify('+1 day'));
    echo "$name: number $number\n";
}

echo "Waiting:\n";
foreach ($kv->keys("$counter.") as $k) {
    echo '- ', $kv->get($k->key)['name'], "\n";
    $kv->delete($k->key);
}
$kv->delete($counter);
