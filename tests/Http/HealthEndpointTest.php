<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\HealthController;
use App\Stats\DatabaseCircuitBreaker;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[CoversClass(HealthController::class)]
final class HealthEndpointTest extends WebTestCase
{
    public function testReportsTheDatabaseAsUp(): void
    {
        $client = self::createClient();

        $this->assertHealth($client, '{"status":"ok","database":"up"}');
    }

    public function testReportsAnUnreachableDatabaseAsDown(): void
    {
        $client = self::createClient();
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, list<array-key>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, array_keys($context)];
            }
        };
        self::getContainer()->set('monolog.logger', $logger);
        // Nothing listens on port 1: a real connection failure, without stopping the database.
        self::getContainer()->set('doctrine.dbal.default_connection', DriverManager::getConnection(
            ['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'app', 'dbname' => 'app'],
        ));

        $this->assertHealth($client, '{"status":"degraded","database":"down"}');
        // One short line per probe: the healthcheck calls every few seconds for as long as the outage lasts.
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => 'warning' === $record[0]));
        self::assertSame([['warning', ['exception_class', 'error']]], $warnings);
    }

    public function testAFailedCheckOpensTheCircuitAndTheNextOneDoesNotQuery(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('cache.circuit_breaker', new class extends ArrayAdapter {
            public function reset(): void
            {
            }
        });
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeQuery')->willThrowException(
            new ConnectionException(new class('boom') extends AbstractException {
            }, null),
        );
        self::getContainer()->set('doctrine.dbal.default_connection', $connection);

        $this->assertHealth($client, '{"status":"degraded","database":"down"}');
        $this->assertHealth($client, '{"status":"degraded","database":"down"}');
        self::assertGreaterThan(0, self::getContainer()->get(DatabaseCircuitBreaker::class)->remainingSeconds());
    }

    public function testAnErrorThatIsNotAConnectionFailureDoesNotOpenTheCircuit(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('cache.circuit_breaker', new class extends ArrayAdapter {
            public function reset(): void
            {
            }
        });
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('executeQuery')->willThrowException(
            new DriverException(new class('boom') extends AbstractException {
            }, null),
        );
        self::getContainer()->set('doctrine.dbal.default_connection', $connection);

        $this->assertHealth($client, '{"status":"degraded","database":"down"}');
        $this->assertHealth($client, '{"status":"degraded","database":"down"}');
    }

    // A bug is not an outage: it must be reported as one, not hidden behind "down".
    public function testAnErrorThatDoesNotComeFromTheDatabaseIsNotReportedAsAnOutage(): void
    {
        $client = self::createClient();
        $connection = self::createStub(Connection::class);
        $connection->method('executeQuery')->willThrowException(new \TypeError('bug'));
        self::getContainer()->set('doctrine.dbal.default_connection', $connection);

        $client->request('GET', '/health');

        self::assertResponseStatusCodeSame(500);
    }

    // A reused connection has no deadline: see config/packages/doctrine.yaml.
    public function testConnectionIsNotPersistent(): void
    {
        self::createClient();
        $params = self::getContainer()->get(Connection::class)->getParams();

        self::assertArrayNotHasKey('persistent', $params);
        self::assertArrayNotHasKey(\PDO::ATTR_PERSISTENT, $params['driverOptions'] ?? []);
    }

    public function testAnInvalidRetryDelayIsAnErrorAndNotNoCircuitBreaker(): void
    {
        $configured = $_ENV['DATABASE_RETRY_AFTER'];
        $_ENV['DATABASE_RETRY_AFTER'] = '0';

        try {
            $client = self::createClient();
            $client->catchExceptions(false);
            $this->expectExceptionMessage('DATABASE_RETRY_AFTER');

            $client->request('GET', '/health');
        } finally {
            $_ENV['DATABASE_RETRY_AFTER'] = $configured;
        }
    }

    // What makes an unreachable database answer in seconds rather than after the default of libpq.
    public function testConnectionGivesUpAfterTheConfiguredTimeout(): void
    {
        self::createClient();
        $params = self::getContainer()->get(Connection::class)->getParams();

        self::assertSame(2, $params['driverOptions'][\PDO::ATTR_TIMEOUT] ?? null);
    }

    private function assertHealth(KernelBrowser $client, string $body): void
    {
        $client->request('GET', '/health');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame($body, $client->getResponse()->getContent());
    }
}
