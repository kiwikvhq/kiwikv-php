<?php

declare(strict_types=1);

namespace KiwiKV;

/** The call got no answer: no connection, or it took too long. */
final class NetworkError extends \RuntimeException
{
}
