<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Domain\FizzBuzzRequest;
use App\Stats\DbalRequestStatsRepository;
use App\Stats\RequestStatsRepository;
use App\Stats\TopRequest;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(DbalRequestStatsRepository::class)]
#[CoversClass(TopRequest::class)]
final class DbalRequestStatsRepositoryTest extends KernelTestCase
{
    protected function setUp(): void
    {
        $this->connection()->executeStatement('TRUNCATE fizzbuzz_request_stats');
    }

    public function testCountsTheFirstRecordOnce(): void
    {
        $this->repository()->record($this->request());

        self::assertEquals(new TopRequest($this->request(), 1), $this->repository()->findMostFrequent());
    }

    public function testCountsTheSameRequestOnOneRow(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->repository()->record($this->request());
        }

        self::assertSame(1, $this->countRows());
        self::assertSame(3, $this->repository()->findMostFrequent()?->hits);
    }

    public function testHashesTheTypedAndOrderedParameters(): void
    {
        $this->repository()->record($this->request(str1: 'fïzz', str2: '/'));

        self::assertSame(
            hash('sha256', '[3,5,100,"fïzz","\/"]'),
            $this->connection()->fetchOne("SELECT encode(request_hash, 'hex') FROM fizzbuzz_request_stats"),
        );
    }

    public function testFindsNothingWhenNothingWasRecorded(): void
    {
        self::assertNull($this->repository()->findMostFrequent());
    }

    public function testFindsTheRequestWithTheMostHits(): void
    {
        $this->repository()->record($this->request(str1: 'once'));
        $this->repository()->record($this->request(str1: 'twice'));
        $this->repository()->record($this->request(str1: 'twice'));

        self::assertEquals(new TopRequest($this->request(str1: 'twice'), 2), $this->repository()->findMostFrequent());
    }

    public function testPrefersTheOldestRequestOnATie(): void
    {
        foreach (['a', 'b', 'c'] as $str1) {
            $this->repository()->record($this->request(str1: $str1));
        }

        // Each one in turn is made the oldest, so that neither the order of insertion nor of hashes can pass.
        foreach (['b', 'c', 'a'] as $age => $str1) {
            $this->connection()->executeStatement(
                'UPDATE fizzbuzz_request_stats SET first_seen_at = now() - make_interval(days => ?) WHERE str1 = ?',
                [$age + 1, $str1],
            );

            self::assertSame($str1, $this->repository()->findMostFrequent()?->request->str1);
        }
    }

    public function testPrefersTheLowestHashOnATieOfHitsAndAge(): void
    {
        $byHash = [];

        foreach (['a', 'b', 'c', 'd'] as $str1) {
            $this->repository()->record($this->request(str1: $str1));
            $byHash[hash('sha256', '[3,5,100,"'.$str1.'","buzz"]')] = $str1;
        }

        $this->connection()->executeStatement('UPDATE fizzbuzz_request_stats SET first_seen_at = now()');
        ksort($byHash, \SORT_STRING);

        // Rows are removed from the winner on, so that every place in the order is checked.
        foreach ($byHash as $str1) {
            self::assertSame($str1, $this->repository()->findMostFrequent()?->request->str1);
            $this->connection()->executeStatement('DELETE FROM fizzbuzz_request_stats WHERE str1 = ?', [$str1]);
        }
    }

    /**
     * @return iterable<string, array{FizzBuzzRequest, FizzBuzzRequest}>
     */
    public static function lookAlikeRequests(): iterable
    {
        yield 'boundary between two strings' => [
            new FizzBuzzRequest(3, 5, 100, 'a', 'bc'),
            new FizzBuzzRequest(3, 5, 100, 'ab', 'c'),
        ];
        yield 'boundary between an integer and a string' => [
            new FizzBuzzRequest(3, 5, 1, '5x', 'buzz'),
            new FizzBuzzRequest(3, 5, 15, 'x', 'buzz'),
        ];
    }

    #[DataProvider('lookAlikeRequests')]
    public function testKeepsDifferentRequestsApart(FizzBuzzRequest $first, FizzBuzzRequest $second): void
    {
        $this->repository()->record($first);
        $this->repository()->record($second);

        self::assertSame(2, $this->countRows());
    }

    public function testReturnsTheParametersUnchanged(): void
    {
        $request = new FizzBuzzRequest(\PHP_INT_MAX, \PHP_INT_MAX - 1, 10000, 'fïzz "\\\' %_', '🐝 ٣ 漢');

        $this->repository()->record($request);

        self::assertEquals(new TopRequest($request, 1), $this->repository()->findMostFrequent());
    }

    private function request(string $str1 = 'fizz', string $str2 = 'buzz'): FizzBuzzRequest
    {
        return new FizzBuzzRequest(3, 5, 100, $str1, $str2);
    }

    private function countRows(): mixed
    {
        return $this->connection()->fetchOne('SELECT count(*) FROM fizzbuzz_request_stats');
    }

    private function repository(): RequestStatsRepository
    {
        return self::getContainer()->get(RequestStatsRepository::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
