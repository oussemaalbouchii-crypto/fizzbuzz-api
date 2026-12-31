<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * The database cannot be reached, or is being left alone after it could not.
 */
final class DatabaseUnavailableException extends \RuntimeException
{
    /**
     * @param int $retryAfter seconds after which a retry makes sense
     */
    public function __construct(public readonly int $retryAfter, ?\Throwable $previous = null)
    {
        parent::__construct('The database is unavailable.', previous: $previous);
    }
}
