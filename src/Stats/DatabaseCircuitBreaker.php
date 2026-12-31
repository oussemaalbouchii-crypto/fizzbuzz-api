<?php

declare(strict_types=1);

namespace App\Stats;

use Doctrine\DBAL\Exception\ConnectionException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Once the database cannot be reached, leaves it alone for a while, so that no thread waits for it
 * again and again. The state is one cache item, shared by the threads of the instance: the time until
 * which the circuit is open. A breaker whose storage fails is closed: it must not block the database.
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

        return \is_float($openUntil) ? max(0, (int) ceil($openUntil - ($this->clock)())) : 0;
    }

    public function open(ConnectionException $failure): void
    {
        // Threads that failed together report one opening. A few may still pass at the same instant.
        if ($this->remainingSeconds() > 0) {
            return;
        }

        $this->logger->error('The database cannot be reached: it is left alone for a while.', [
            'retry_after' => $this->retryAfter,
            'exception' => $failure,
        ]);

        try {
            // One second more than the delay: the pool counts whole seconds, the value is what decides.
            $this->pool->save($this->pool->getItem(self::KEY)
                ->set(($this->clock)() + $this->retryAfter)
                ->expiresAfter($this->retryAfter + 1));
        } catch (\Throwable $exception) {
            $this->logger->warning('The state of the database circuit breaker could not be saved.', ['exception' => $exception]);
        }
    }
}
