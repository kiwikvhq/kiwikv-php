<?php

declare(strict_types=1);

namespace KiwiKV;

class VersionInfo
{
    /**
     * @param string      $versionId Id of the version: use with get(version: …) and ifMatch.
     * @param string|null $updatedAt When it was saved (ISO time).
     * @param int|null    $expiresAt Unix seconds, when the value expires.
     */
    public function __construct(
        public readonly string $versionId,
        public readonly ?string $updatedAt,
        public readonly ?string $contentType,
        public readonly ?int $expiresAt,
    ) {
    }
}
