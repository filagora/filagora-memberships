<?php

declare(strict_types=1);

namespace Filagora\Memberships\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A billing provider could not be asked just now (it was unreachable, or answered with an error of
 * its own). Asking again later may work, so a webhook that needed the answer is not acknowledged.
 */
final class ProviderUnavailable extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
