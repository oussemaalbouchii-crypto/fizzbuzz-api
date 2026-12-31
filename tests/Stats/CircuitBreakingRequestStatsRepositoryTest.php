<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Domain\FizzBuzzRequest;
use App\Stats\CircuitBreakingRequestStatsRepository;
use App\Stats\DatabaseCircuitBreaker;
use App\Stats\DatabaseUnavailableException;
use App\Stats\RequestStatsRepository;
use App\Stats\TopRequest;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[CoversClass(CircuitBreakingRequestStatsRepository::class)]
#[CoversClass(DatabaseUnavailableException::class)]
final class CircuitBreakingRequestStatsRepositoryTest extends TestCase
{
    private float $now = 1000.0;

    public function testPassesThroughWhileTheDatabaseAnswers(): void
    {
        $top = new TopRequest(self::request(), 3);
        $inner = $this->createMock(RequestStatsRepository::class);
        $inner->expects(self::once())->method('record')->with(self::request());
        $inner->method('findMostFrequent')->willReturn($top);
        $repository = $this->decorate($inner);

        $repository->record(self::request());

        self::assertSame($top, $repository->findMostFrequent());
    }

    public function testDropsTheHitsAfterAConnectionFailureThenTriesAgain(): void
    {
        $inner = $this->createMock(RequestStatsRepository::class);
        $inner->expects(self::exactly(2))->method('record')->willThrowException(self::connectionFailure());
        $repository = $this->decorate($inner);

        $repository->record(self::request());
        $repository->record(self::request());
        $this->now += 5;
        $repository->record(self::request());
    }

    public function testReportsTheFailingReadAsUnavailableForTheFullDelay(): void
    {
        $failure = self::connectionFailure();
        $inner = self::createStub(RequestStatsRepository::class);
        $inner->method('findMostFrequent')->willThrowException($failure);

        try {
            $this->decorate($inner)->findMostFrequent();
            self::fail('No exception.');
        } catch (DatabaseUnavailableException $exception) {
            self::assertSame(5, $exception->retryAfter);
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    public function testRefusesToReadWhileOpenWithTheRemainingTime(): void
    {
        $inner = $this->createMock(RequestStatsRepository::class);
        $inner->expects(self::once())->method('record')->willThrowException(self::connectionFailure());
        $inner->expects(self::never())->method('findMostFrequent');
        $repository = $this->decorate($inner);
        $repository->record(self::request());
        $this->now += 3;

        try {
            $repository->findMostFrequent();
            self::fail('No exception.');
        } catch (DatabaseUnavailableException $exception) {
            self::assertSame(2, $exception->retryAfter);
        }
    }

    public function testAnSqlErrorDoesNotOpenTheCircuit(): void
    {
        $failure = new DriverException(new class('boom') extends AbstractException {
        }, null);
        $inner = $this->createMock(RequestStatsRepository::class);
        $inner->expects(self::exactly(2))->method('record')->willThrowException($failure);
        $repository = $this->decorate($inner);

        foreach ([1, 2] as $attempt) {
            try {
                $repository->record(self::request());
                self::fail('No exception.');
            } catch (DriverException $exception) {
                self::assertSame($failure, $exception);
            }
        }
    }

    private function decorate(RequestStatsRepository $inner): CircuitBreakingRequestStatsRepository
    {
        return new CircuitBreakingRequestStatsRepository(
            $inner,
            new DatabaseCircuitBreaker(new ArrayAdapter(), new NullLogger(), 5, fn (): float => $this->now),
        );
    }

    private static function request(): FizzBuzzRequest
    {
        return new FizzBuzzRequest(3, 5, 15, 'fizz', 'buzz');
    }

    private static function connectionFailure(): ConnectionException
    {
        return new ConnectionException(new class('boom') extends AbstractException {
        }, null);
    }
}
