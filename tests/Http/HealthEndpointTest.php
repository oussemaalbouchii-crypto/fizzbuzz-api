<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\HealthController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversClass;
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
        // Nothing listens on port 1: a real connection failure, without stopping the database.
        self::getContainer()->set('doctrine.dbal.default_connection', DriverManager::getConnection(
            ['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'app', 'dbname' => 'app'],
        ));

        $this->assertHealth($client, '{"status":"degraded","database":"down"}');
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
