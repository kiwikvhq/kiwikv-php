<?php

declare(strict_types=1);

namespace KiwiKV;

final class KeyListing
{
    public function __construct(
        public readonly string $key,
        public readonly int $size,
        public readonly string $lastModified,
        public readonly string $versionId,
    ) {
    }
}
