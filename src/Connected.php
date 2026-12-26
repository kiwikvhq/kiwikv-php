<?php

declare(strict_types=1);

namespace KiwiKV;

/** An approved key, and a client that uses it. */
final class Connected
{
    public function __construct(
        public readonly KiwiKV $client,
        #[\SensitiveParameter]
        public readonly string $apiKey,
        public readonly string $keyId,
        public readonly string $namespace,
        public readonly bool $readOnly,
    ) {
    }
}
