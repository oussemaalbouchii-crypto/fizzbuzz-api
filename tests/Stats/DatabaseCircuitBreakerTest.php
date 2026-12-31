<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\DatabaseCircuitBreaker;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Exception\CacheException;

#[CoversClass(DatabaseCircuitBreaker::class)]
final class DatabaseCircuitBreakerTest extends TestCase
{
    private float $now = 1000.0;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testIsClosedUntilAFailure(): void
    {
        self::assertSame(0, $this->breaker(new ArrayAdapter())->remainingSeconds());
    }

    public function testStaysOpenForTheDelayThenLetsTheDatabaseBeTriedAgain(): void
    {
        $breaker = $this->breaker(new ArrayAdapter());

        $breaker->open(self::failure());

        self::assertSame(5, $breaker->remainingSeconds());
        $this->now += 3.5;
        self::assertSame(2, $breaker->remainingSeconds());
        $this->now += 1.4;
        self::assertSame(1, $breaker->remainingSeconds());
        $this->now += 0.1;
        self::assertSame(0, $breaker->remainingSeconds());

        $breaker->open(self::failure());
        self::assertSame(5, $breaker->remainingSeconds());
    }

    public function testSharesItsStateThroughThePool(): void
    {
        $pool = new ArrayAdapter();

        $this->breaker($pool)->open(self::failure());

        self::assertSame(5, $this->breaker($pool)->remainingSeconds());
    }

    public function testLogsOnceEachTimeItOpens(): void
    {
        $breaker = $this->breaker(new ArrayAdapter());
        $failure = self::failure();

        $breaker->open($failure);
        $breaker->open($failure);

        self::assertSame(
            [['error', 'The database cannot be reached: it is left alone for a while.', ['retry_after' => 5, 'exception' => $failure]]],
            $this->logger->records,
        );
    }

    public function testLogsAgainWhenItReopens(): void
    {
        $breaker = $this->breaker(new ArrayAdapter());

        $breaker->open(self::failure());
        $this->now += 5;
        $breaker->open(self::failure());

        self::assertCount(2, $this->logger->records);
    }

    public function testIsClosedWhenItsStorageFails(): void
    {
        $pool = self::createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willThrowException(new CacheException('APCu is not enabled.'));
        $breaker = $this->breaker($pool);

        $breaker->open(self::failure());

        self::assertSame(0, $breaker->remainingSeconds());
    }

    // The wall clock can be set back: what is left must not grow beyond the delay.
    public function testNeverAnnouncesMoreThanTheDelay(): void
    {
        $breaker = $this->breaker(new ArrayAdapter());
        $breaker->open(self::failure());

        $this->now -= 3600;

        self::assertSame(5, $breaker->remainingSeconds());
    }

    public function testSaysSoWhenTheCircuitCannotBeOpened(): void
    {
        $pool = self::createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn(self::createStub(CacheItemInterface::class));
        $pool->method('save')->willReturn(false);
        $failure = self::failure();

        $this->breaker($pool)->open($failure);

        self::assertSame(
            [['error', 'The database cannot be reached, and the circuit could not be opened: the next call tries it again.', ['retry_after' => 5, 'exception' => $failure]]],
            $this->logger->records,
        );
    }

    public function testIsClosedWhenItsStorageDoesNotKeepTheState(): void
    {
        $pool = self::createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn(self::createStub(CacheItemInterface::class));
        $pool->method('save')->willReturn(false);
        $breaker = $this->breaker($pool);

        $breaker->open(self::failure());

        self::assertSame(0, $breaker->remainingSeconds());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidDelays(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-5];
    }

    #[DataProvider('invalidDelays')]
    public function testRefusesADelayThatWouldDisableIt(int $delay): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('DATABASE_RETRY_AFTER');

        new DatabaseCircuitBreaker(new ArrayAdapter(), $this->logger, $delay);
    }

    private function breaker(CacheItemPoolInterface $pool): DatabaseCircuitBreaker
    {
        return new DatabaseCircuitBreaker($pool, $this->logger, 5, fn (): float => $this->now);
    }

    private static function failure(): ConnectionException
    {
        return new ConnectionException(new class('boom') extends AbstractException {
        }, null);
    }
}
