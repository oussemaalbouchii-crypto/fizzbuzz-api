<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\ExceptionListener;
use App\Http\InvalidQueryException;
use App\Http\ProblemResponder;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(ExceptionListener::class)]
final class ExceptionListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{\Throwable, int, list<mixed>}>
     */
    public static function exceptions(): iterable
    {
        yield 'unexpected exception' => [new \RuntimeException('boom'), 500, ['error']];
        yield 'engine error' => [new \TypeError('boom'), 500, ['error']];
        yield 'database unreachable' => [new ConnectionException(self::driverError(), null), 503, ['error']];
        yield 'other database error' => [new DriverException(self::driverError(), null), 500, ['error']];
        yield 'HTTP 503' => [new ServiceUnavailableHttpException(), 503, ['error']];
        yield 'HTTP 404' => [new NotFoundHttpException(), 404, []];
        yield 'invalid query' => [new InvalidQueryException([]), 400, []];
    }

    private static function driverError(): AbstractException
    {
        return new class('boom') extends AbstractException {
        };
    }

    /**
     * @param list<mixed> $levels
     */
    #[DataProvider('exceptions')]
    public function testLogsServerErrorsOnly(\Throwable $exception, int $status, array $levels): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $levels = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->levels[] = $level;
            }
        };
        $event = $this->eventFor($exception);

        new ExceptionListener(new ProblemResponder(), $logger)($event);

        self::assertSame($status, $event->getResponse()?->getStatusCode());
        self::assertSame($levels, $logger->levels);
    }

    public function testKeepsTheHeadersOfAnHttpException(): void
    {
        $event = $this->eventFor(new ServiceUnavailableHttpException(30));

        new ExceptionListener(new ProblemResponder(), new class extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
            }
        })($event);

        self::assertSame('30', $event->getResponse()?->headers->get('Retry-After'));
    }

    private function eventFor(\Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent(
            self::createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );
    }
}
