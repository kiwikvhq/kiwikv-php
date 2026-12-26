<?php

declare(strict_types=1);

namespace KiwiKV;

/** An answer the API refused, with its status and reason. */
final class KiwiError extends \RuntimeException
{
    /** @param int|null $retryAfter Seconds to wait, on 429. */
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message !== '' ? $message : "kiwikv answered $status", $status);
    }

    /** 412: ifMatch or onlyIfNew didn't hold. */
    public function isConflict(): bool
    {
        return $this->status === 412;
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    /** 403: a read-only key tried to write, or the key is outside this API key's prefix. */
    public function isReadOnly(): bool
    {
        return $this->status === 403;
    }
}
