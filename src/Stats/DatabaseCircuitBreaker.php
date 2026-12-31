<?php

declare(strict_types=1);

namespace App\Stats;

use Doctrine\DBAL\Exception\ConnectionException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Once the database cannot be reached, leaves it alone for a while, so that no thread waits for it
 * again and again. The state is one cache item, shared by the threads of the instance: the time until
 * which the circuit is open. A breaker that cannot read or write it is closed: it must not block the
 * database. This covers failures at run time: with APCu disabled, the pool cannot even be built.
 */
final readonly class DatabaseCircuitBreaker
{
    private const string KEY = 'database_open_until';

    /** @var \Closure(): float */
    private \Closure $clock;

    /**
     * @param int                      $retryAfter seconds during which the circuit stays open
     * @param (\Closure(): float)|null $clock      the current Unix time, for tests
     */
    public function __construct(
        private CacheItemPoolInterface $pool,
        private LoggerInterface $logger,
        public int $retryAfter,
        ?\Closure $clock = null,
    ) {
        if ($retryAfter < 1) {
            throw new \LogicException('DATABASE_RETRY_AFTER must be a positive integer.');
        }

        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Seconds before the database may be tried again, rounded up. 0 when the circuit is closed.
     */
    public function remainingSeconds(): int
    {
        try {
            $openUntil = $this->pool->getItem(self::KEY)->get();
        } catch (\Throwable) {
            return 0;
        }

        // Capped, since the wall clock can be set back.
        return \is_float($openUntil) ? max(0, min($this->retryAfter, (int) ceil($openUntil - ($this->clock)()))) : 0;
    }

    public function open(ConnectionException $failure): void
    {
        // Threads that failed together report one opening. A few may still pass at the same instant.
        if ($this->remainingSeconds() > 0) {
            return;
        }

        try {
            // One second more than the delay: the pool counts whole seconds, the value is what decides.
            $opened = $this->pool->save($this->pool->getItem(self::KEY)
                ->set(($this->clock)() + $this->retryAfter)
                ->expiresAfter($this->retryAfter + 1));
        } catch (\Throwable $exception) {
            $this->logger->warning('The state of the database circuit breaker could not be saved.', ['exception' => $exception]);
            $opened = false;
        }

        $this->logger->error($opened
            ? 'The database cannot be reached: it is left alone for a while.'
            : 'The database cannot be reached, and the circuit could not be opened: the next call tries it again.', [
                'retry_after' => $this->retryAfter,
                'exception' => $failure,
            ]);
    }
}
