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
    // The first insert of a request happens once: several rounds give that race several chances.
    private const int ROUNDS = 3;
    private const int PROCESSES = 8;
    private const int RECORDS_PER_PROCESS = 100;
    // Far above the normal duration of a round, so that only a stuck process reaches it.
    private const int ROUND_TIMEOUT_SECONDS = 30;

    /** @var list<resource> */
    private array $processes = [];

    /** @var list<array<int, resource>> */
    private array $pipes = [];

    /** @var list<resource> */
    private array $errors = [];

    /** @var array<int, string> */
    private array $outputs = [];

    protected function tearDown(): void
    {
        // Left over only when a round failed: no process may outlive the test.
        foreach ($this->processes as $process) {
            if (\is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }

        parent::tearDown();
    }

    public function testLosesNoHitWhenProcessesRecordTheSameNewRequest(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            self::getContainer()->get(Connection::class)->executeStatement('TRUNCATE fizzbuzz_request_stats');
            $request = new FizzBuzzRequest(3, 5, 100, 'round'.$round, 'buzz');

            $this->recordConcurrently($request);

            self::assertEquals(
                new TopRequest($request, self::PROCESSES * self::RECORDS_PER_PROCESS),
                self::getContainer()->get(RequestStatsRepository::class)->findMostFrequent(),
            );
        }
    }

    private function recordConcurrently(FizzBuzzRequest $request): void
    {
        $deadline = microtime(true) + self::ROUND_TIMEOUT_SECONDS;
        $command = [
            \PHP_BINARY,
            \dirname(__DIR__).'/Support/record_requests.php',
            (string) $request->int1,
            (string) $request->int2,
            (string) $request->limit,
            $request->str1,
            $request->str2,
            (string) self::RECORDS_PER_PROCESS,
        ];
        $this->processes = $this->pipes = $this->errors = $this->outputs = [];

        for ($i = 0; $i < self::PROCESSES; ++$i) {
            // A file, so that a process never blocks on errors that are only read once it has ended.
            $errors = tmpfile();
            self::assertIsResource($errors);
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], $errors], $pipes);
            self::assertIsResource($process);
            $this->processes[] = $process;
            $this->pipes[] = $pipes;
            $this->errors[] = $errors;
            $this->outputs[] = '';
        }

        // Released only once every process is connected: their first inserts then compete.
        $this->readOutputs($deadline, untilFirstLine: true);

        foreach ($this->outputs as $i => $output) {
            if ("ready\n" !== $output) {
                self::fail('A process is not ready. '.$this->describe($i));
            }
        }

        foreach ($this->pipes as $pipes) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }

        $this->readOutputs($deadline, untilFirstLine: false);

        foreach ($this->processes as $i => $process) {
            fclose($this->pipes[$i][1]);
            self::assertSame(0, proc_close($process), $this->describe($i));
        }
    }

    /**
     * Reads what the processes write, until each one has written a line, or has closed its output.
     */
    private function readOutputs(float $deadline, bool $untilFirstLine): void
    {
        $open = array_map(static fn (array $pipes) => $pipes[1], $this->pipes);

        while (true) {
            foreach ($open as $i => $pipe) {
                if (feof($pipe) || ($untilFirstLine && str_contains($this->outputs[$i], "\n"))) {
                    unset($open[$i]);
                }
            }

            if ([] === $open) {
                return;
            }

            $readable = $open;
            $write = $except = null;
            $remaining = (int) (max(0.0, $deadline - microtime(true)) * 1_000_000);

            if (0 === $remaining || 0 === stream_select($readable, $write, $except, intdiv($remaining, 1_000_000), $remaining % 1_000_000)) {
                $this->failOnDeadline();
            }

            foreach ($readable as $pipe) {
                $i = array_search($pipe, $open, true);
                self::assertIsInt($i);
                $this->outputs[$i] .= (string) fread($pipe, 8192);
            }
        }
    }

    private function failOnDeadline(): never
    {
        foreach ($this->processes as $process) {
            proc_terminate($process, 9);
        }

        self::fail(\sprintf(
            "The processes did not finish in %d seconds.\n%s",
            self::ROUND_TIMEOUT_SECONDS,
            implode("\n", array_map($this->describe(...), array_keys($this->processes))),
        ));
    }

    private function describe(int $process): string
    {
        rewind($this->errors[$process]);

        return \sprintf(
            'Process %d, output: "%s", errors: "%s"',
            $process,
            $this->outputs[$process],
            stream_get_contents($this->errors[$process]),
        );
    }
}
