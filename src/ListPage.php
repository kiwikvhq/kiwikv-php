<?php

declare(strict_types=1);

namespace KiwiKV;

final class ListPage
{
    /**
     * @param list<KeyListing> $keys
     * @param string|null      $cursor Pass to list() for the next page; null on the last one.
     */
    public function __construct(
        public readonly array $keys,
        public readonly ?string $cursor,
    ) {
    }
}
