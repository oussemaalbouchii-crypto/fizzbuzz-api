<?php

declare(strict_types=1);

namespace App\Stats;

use App\Domain\FizzBuzzRequest;

/**
 * The most frequent request and the number of times it was served.
 */
final readonly class TopRequest
{
    public function __construct(
        public FizzBuzzRequest $request,
        public int $hits,
    ) {
    }
}
