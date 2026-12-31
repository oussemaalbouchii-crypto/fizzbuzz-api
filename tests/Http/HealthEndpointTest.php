<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\HealthController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
