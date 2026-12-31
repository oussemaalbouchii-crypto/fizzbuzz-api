<?php

declare(strict_types=1);

namespace App\Stats;

use App\Domain\FizzBuzzRequest;
use Doctrine\DBAL\Exception\ConnectionException;

/**
 * Does not call the database while the circuit is open, and opens it when the database cannot be
 * reached. Other database errors pass through and leave the circuit closed.
 */
final readonly class CircuitBreakingRequestStatsRepository implements RequestStatsRepository
{
    public function __construct(
        private RequestStatsRepository $repository,
        private DatabaseCircuitBreaker $breaker,
    ) {
    }

    public function record(FizzBuzzRequest $request): void
    {
        // The hit is dropped, silently: the opening of the circuit was logged once.
        if ($this->breaker->remainingSeconds() > 0) {
            return;
        }

        try {
            $this->repository->record($request);
        } catch (ConnectionException $exception) {
            $this->breaker->open($exception);
        }
    }

    public function findMostFrequent(): ?TopRequest
    {
        $remaining = $this->breaker->remainingSeconds();

        if ($remaining > 0) {
            throw new DatabaseUnavailableException($remaining);
        }

        try {
            return $this->repository->findMostFrequent();
        } catch (ConnectionException $exception) {
            $this->breaker->open($exception);

            throw new DatabaseUnavailableException($this->breaker->retryAfter, $exception);
        }
    }
}
