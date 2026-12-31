<?php

declare(strict_types=1);

/*
 * Records one request many times from its own process, for ConcurrentRecordingTest.
 *
 * Arguments: int1 int2 limit str1 str2 times.
 * It writes "ready" once connected, then waits for a line on its input, so that all the processes start
 * recording at the same time. An uncaught exception gives a non-zero exit code.
 */

use App\Domain\FizzBuzzRequest;
use App\Kernel;
use App\Stats\DbalRequestStatsRepository;
use Doctrine\DBAL\Connection;

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';

require dirname(__DIR__).'/bootstrap.php';

$arguments = $_SERVER['argv'] ?? null;

if (!is_array($arguments) || 7 !== count($arguments)) {
    throw new InvalidArgumentException('Expected: int1 int2 limit str1 str2 times.');
}

[, $int1, $int2, $limit, $str1, $str2, $times] = $arguments;

if (!is_numeric($int1) || !is_numeric($int2) || !is_numeric($limit) || !is_string($str1) || !is_string($str2) || !is_numeric($times)) {
    throw new InvalidArgumentException('Invalid argument.');
}

$request = new FizzBuzzRequest((int) $int1, (int) $int2, (int) $limit, $str1, $str2);

$kernel = new Kernel('test', true);
$kernel->boot();
// "doctrine" is public: the repository is private, so it is built here on the connection of the kernel.
$connection = $kernel->getContainer()->get('doctrine')->getConnection();

if (!$connection instanceof Connection) {
    throw new LogicException('A DBAL connection was expected.');
}

$repository = new DbalRequestStatsRepository($connection);
$connection->executeQuery('SELECT 1');

echo "ready\n";

// The input is closed without a "go" when the parent gives up: nothing must then be written.
if ("go\n" !== fgets(\STDIN)) {
    throw new RuntimeException('Not released.');
}

for ($i = 0; $i < (int) $times; ++$i) {
    $repository->record($request);
}
