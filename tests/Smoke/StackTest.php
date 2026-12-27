<?php

declare(strict_types=1);

namespace App\Tests\Smoke;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversNothing]
final class StackTest extends KernelTestCase
{
    public function testKernelBootsInTestEnvironment(): void
    {
        self::assertSame('test', self::bootKernel()->getEnvironment());
    }

    public function testDatabaseAnswers(): void
    {
        self::assertSame(1, $this->fetchValue('SELECT 1'));
    }

    public function testDatabaseIsPostgreSql18(): void
    {
        $version = $this->fetchValue('SELECT version()');
        self::assertIsString($version);
        self::assertStringStartsWith('PostgreSQL 18.', $version);
    }

    public function testConnectionTargetsTheTestDatabase(): void
    {
        $database = $this->fetchValue('SELECT current_database()');
        self::assertIsString($database);
        self::assertStringEndsWith('_test', $database);
    }

    private function fetchValue(string $query): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne($query);
    }
}
