<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Domain\FizzBuzzRequest;
use App\Stats\CircuitBreakingRequestStatsRepository;
use App\Stats\DatabaseCircuitBreaker;
use App\Stats\DatabaseUnavailableException;
use App\Stats\RecordRequestListener;
use App\Stats\RequestStatsRepository;
use App\Stats\TopRequest;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(CircuitBreakingRequestStatsRepository::class)]
#[CoversClass(DatabaseUnavailableException::class)]
final class CircuitBreakingRequestStatsRepositoryTest extends TestCase
{
    private float $now = 1000.0;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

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

    public function testLogsTheFailedWriteOnceAndNothingForTheDroppedHits(): void
    {
        $inner = self::createStub(RequestStatsRepository::class);
        $inner->method('record')->willThrowException(self::connectionFailure());
        $repository = $this->decorate($inner);
        $listener = new RecordRequestListener($repository, $this->logger);
        $event = new TerminateEvent(
            self::createStub(HttpKernelInterface::class),
            new Request(attributes: ['fizzbuzz_request' => self::request()]),
            new Response(),
        );

        $listener($event);

        self::assertSame(
            ['The database cannot be reached: it is left alone for a while.'],
            array_column($this->logger->records, 1),
        );

        $this->logger->records = [];
        $listener($event);
        $listener($event);

        self::assertSame([], $this->logger->records);
    }

    public function testAnSqlErrorOnReadDoesNotOpenTheCircuit(): void
    {
        $failure = new DriverException(new class('boom') extends AbstractException {
        }, null);
        $inner = $this->createMock(RequestStatsRepository::class);
        $inner->expects(self::exactly(2))->method('findMostFrequent')->willThrowException($failure);
        $repository = $this->decorate($inner);

        foreach ([1, 2] as $attempt) {
            try {
                $repository->findMostFrequent();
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
            new DatabaseCircuitBreaker(new ArrayAdapter(), $this->logger, 5, fn (): float => $this->now),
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
