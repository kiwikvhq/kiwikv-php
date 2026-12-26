<?php

declare(strict_types=1);

namespace KiwiKV;

/** What to show your person: they open $url and check $code. */
final class ConnectRequest
{
    /** @param int $expiresIn Seconds until the code stops working. */
    public function __construct(
        public readonly string $code,
        public readonly string $url,
        public readonly int $expiresIn,
    ) {
    }
}
