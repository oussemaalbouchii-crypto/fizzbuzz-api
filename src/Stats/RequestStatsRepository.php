<?php

declare(strict_types=1);

namespace App\Stats;

use App\Domain\FizzBuzzRequest;

interface RequestStatsRepository
{
    public function record(FizzBuzzRequest $request): void;

    /**
     * On a tie, the request seen first wins. Null when nothing was recorded.
     */
    public function findMostFrequent(): ?TopRequest;
}
