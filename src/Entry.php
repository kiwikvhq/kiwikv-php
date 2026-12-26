<?php

declare(strict_types=1);

namespace KiwiKV;

/** A value with its version id, time and expiry. */
final class Entry extends VersionInfo
{
    public function __construct(
        public readonly mixed $value,
        string $versionId,
        ?string $updatedAt,
        ?string $contentType,
        ?int $expiresAt,
    ) {
        parent::__construct($versionId, $updatedAt, $contentType, $expiresAt);
    }
}
