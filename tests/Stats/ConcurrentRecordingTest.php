<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Domain\FizzBuzzRequest;
use App\Stats\DbalRequestStatsRepository;
use App\Stats\RequestStatsRepository;
use App\Stats\TopRequest;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(DbalRequestStatsRepository::class)]
final class ConcurrentRecordingTest extends KernelTestCase
{
    private const int PROCESSES = 8;
    private const int RECORDS_PER_PROCESS = 250;

    public function testLosesNoHitWhenProcessesRecordTheSameNewRequest(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('TRUNCATE fizzbuzz_request_stats');

        $processes = [];
        $pipes = [];
        $errors = [];
        $command = [\PHP_BINARY, \dirname(__DIR__).'/Support/record_requests.php', '3', '5', '100', 'fizz', 'buzz', (string) self::RECORDS_PER_PROCESS];

        for ($i = 0; $i < self::PROCESSES; ++$i) {
            // A file, so that a process never blocks on errors that are only read once it has ended.
            $errors[$i] = tmpfile();
            self::assertIsResource($errors[$i]);
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], $errors[$i]], $pipes[$i]);
            self::assertIsResource($process);
            $processes[$i] = $process;
        }

        // Released only once every process is connected: their first inserts then compete.
        foreach ($pipes as $i => $pipe) {
            $line = fgets($pipe[1]);
            rewind($errors[$i]);
            self::assertSame("ready\n", $line, (string) stream_get_contents($errors[$i]));
        }

        foreach ($pipes as $pipe) {
            fwrite($pipe[0], "go\n");
            fclose($pipe[0]);
        }

        foreach ($processes as $i => $process) {
            $output = stream_get_contents($pipes[$i][1]);
            fclose($pipes[$i][1]);

            $exitCode = proc_close($process);
            rewind($errors[$i]);

            self::assertSame(0, $exitCode, $output.stream_get_contents($errors[$i]));
        }

        self::assertEquals(
            new TopRequest(new FizzBuzzRequest(3, 5, 100, 'fizz', 'buzz'), self::PROCESSES * self::RECORDS_PER_PROCESS),
            self::getContainer()->get(RequestStatsRepository::class)->findMostFrequent(),
        );
    }
}
