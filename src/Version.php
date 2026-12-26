<?php

declare(strict_types=1);

namespace KiwiKV;

final class Version
{
    public function __construct(
        public readonly string $versionId,
        public readonly string $lastModified,
        public readonly bool $isDeleteMarker,
        public readonly int $size,
    ) {
    }
}
