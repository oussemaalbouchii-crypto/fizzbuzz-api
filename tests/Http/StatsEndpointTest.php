<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Domain\FizzBuzzRequest;
use App\Http\ExceptionListener;
use App\Http\StatsController;
use App\Stats\CircuitBreakingRequestStatsRepository;
use App\Stats\DatabaseCircuitBreaker;
use App\Stats\DbalRequestStatsRepository;
use App\Stats\RecordRequestListener;
use App\Stats\RequestStatsRepository;
use App\Stats\TopRequest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionException;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

#[CoversClass(StatsController::class)]
#[CoversClass(RecordRequestListener::class)]
#[CoversClass(ExceptionListener::class)]
final class StatsEndpointTest extends WebTestCase
{
    private const string FIZZ_BUZZ = '/fizzbuzz?int1=3&int2=5&limit=15&str1=fizz&str2=buzz';
    private const string OTHER = '/fizzbuzz?int1=2&int2=7&limit=15&str1=foo&str2=bar';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('TRUNCATE fizzbuzz_request_stats');
    }

    public function testReportsThatNothingWasRecorded(): void
    {
        $this->assertStats('{"request":null,"hits":0}');
    }

    public function testReportsTheMostFrequentRequest(): void
    {
        $this->client->request('GET', self::OTHER);
        $this->client->request('GET', self::FIZZ_BUZZ);
        $this->client->request('GET', self::FIZZ_BUZZ);

        $this->assertStats('{"request":{"int1":3,"int2":5,"limit":15,"str1":"fizz","str2":"buzz"},"hits":2}');
    }

    public function testWritesNonAsciiCharactersAsTheyAre(): void
    {
        $this->client->request('GET', '/fizzbuzz', ['int1' => '2', 'int2' => '3', 'limit' => '3', 'str1' => 'fïzz', 'str2' => '🐝']);

        $this->assertStats('{"request":{"int1":2,"int2":3,"limit":3,"str1":"fïzz","str2":"🐝"},"hits":1}');
    }

    public function testCountsSuccessfulFizzBuzzRequestsOnly(): void
    {
        $this->client->request('GET', '/fizzbuzz?int1=0&int2=5&limit=15&str1=fizz&str2=buzz');
        self::assertResponseStatusCodeSame(400);
        $this->client->request('GET', '/nope');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/stats');

        $this->assertStats('{"request":null,"hits":0}');
    }

    public function testDoesNotCountHeadRequests(): void
    {
        $this->client->request('HEAD', self::FIZZ_BUZZ);
        self::assertResponseStatusCodeSame(200);

        $this->assertStats('{"request":null,"hits":0}');
    }

    public function testIgnoresUnsuccessfulResponses(): void
    {
        $listener = self::getContainer()->get(RecordRequestListener::class);
        $kernel = self::$kernel ?? self::fail('No kernel.');
        $request = new Request(attributes: ['fizzbuzz_request' => new FizzBuzzRequest(3, 5, 15, 'fizz', 'buzz')]);

        $listener(new TerminateEvent($kernel, $request, new Response(status: 500)));

        $this->assertStats('{"request":null,"hits":0}');
    }

    public function testAFailingRecordDoesNotChangeTheResponseAndIsLogged(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $context];
            }
        };
        $failure = new \RuntimeException('boom');
        self::getContainer()->set('monolog.logger', $logger);
        self::getContainer()->set(RequestStatsRepository::class, new class($failure) implements RequestStatsRepository {
            public function __construct(private readonly \Throwable $failure)
            {
            }

            public function record(FizzBuzzRequest $request): void
            {
                throw $this->failure;
            }

            public function findMostFrequent(): ?TopRequest
            {
                throw $this->failure;
            }
        });

        $this->client->request('GET', self::FIZZ_BUZZ);

        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('["1","2","fizz"', (string) $this->client->getResponse()->getContent());
        $errors = array_values(array_filter($logger->records, static fn (array $record): bool => 'error' === $record[0]));
        self::assertSame(
            [['error', ['int1' => 3, 'int2' => 5, 'limit' => 15, 'str1' => 'fizz', 'str2' => 'buzz', 'exception' => $failure]]],
            $errors,
        );
    }

    public function testAnUnreachableDatabaseBreaksStatisticsOnly(): void
    {
        // Nothing listens on port 1: a real connection failure, without stopping the database.
        $unreachable = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'app', 'dbname' => 'app']);
        self::getContainer()->set(RequestStatsRepository::class, new CircuitBreakingRequestStatsRepository(
            new DbalRequestStatsRepository($unreachable),
            self::getContainer()->get(DatabaseCircuitBreaker::class),
        ));
        $this->client->disableReboot();

        $this->client->request('GET', self::FIZZ_BUZZ);
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/stats');
        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        // The failing call itself, with the full delay: the array pool of the circuit breaker is emptied
        // between two requests, so this one does not find the circuit opened by the first.
        self::assertResponseHeaderSame('Retry-After', '5');
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Service Unavailable', 'status' => 503, 'detail' => 'The statistics are temporarily unavailable.'],
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    public function testAnOpenCircuitAnswersAtOnceAndLeavesFizzBuzzAlone(): void
    {
        $this->client->disableReboot();
        self::getContainer()->set('cache.circuit_breaker', new class extends ArrayAdapter {
            public function reset(): void
            {
            }
        });
        self::getContainer()->get(DatabaseCircuitBreaker::class)->open(new ConnectionException(new class('boom') extends AbstractException {
        }, null));

        $this->client->request('GET', self::FIZZ_BUZZ);
        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('["1","2","fizz"', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/stats');
        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertContains($this->client->getResponse()->headers->get('Retry-After'), ['4', '5']);
        // The database is up: nothing was written because nothing was tried.
        self::assertSame(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT count(*) FROM fizzbuzz_request_stats'));
    }

    private function assertStats(string $body): void
    {
        $this->client->request('GET', '/stats');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame($body, $this->client->getResponse()->getContent());
    }
}
