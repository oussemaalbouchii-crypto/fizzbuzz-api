<?php

declare(strict_types=1);

namespace App\Stats;

use App\Domain\FizzBuzzRequest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * One row per set of parameters, identified by a hash: strings of any length fit in the primary key.
 */
final readonly class DbalRequestStatsRepository implements RequestStatsRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function record(FizzBuzzRequest $request): void
    {
        // One statement, atomic without a transaction: concurrent records of a new request are all counted.
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO fizzbuzz_request_stats (request_hash, int1, int2, limit_value, str1, str2)
                VALUES (:request_hash, :int1, :int2, :limit_value, :str1, :str2)
                ON CONFLICT (request_hash) DO UPDATE SET hits = fizzbuzz_request_stats.hits + 1
                SQL,
            [
                'request_hash' => $this->hashOf($request),
                'int1' => $request->int1,
                'int2' => $request->int2,
                'limit_value' => $request->limit,
                'str1' => $request->str1,
                'str2' => $request->str2,
            ],
            [
                'request_hash' => ParameterType::BINARY,
                'int1' => ParameterType::INTEGER,
                'int2' => ParameterType::INTEGER,
                'limit_value' => ParameterType::INTEGER,
            ],
        );
    }

    public function findMostFrequent(): ?TopRequest
    {
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT int1, int2, limit_value, str1, str2, hits
            FROM fizzbuzz_request_stats
            ORDER BY hits DESC, first_seen_at ASC, request_hash ASC
            LIMIT 1
            SQL);

        if (false === $row) {
            return null;
        }

        return new TopRequest(
            new FizzBuzzRequest(
                $this->integer($row['int1']),
                $this->integer($row['int2']),
                $this->integer($row['limit_value']),
                $this->string($row['str1']),
                $this->string($row['str2']),
            ),
            $this->integer($row['hits']),
        );
    }

    /**
     * The raw SHA-256 of the typed and ordered parameters: JSON keeps the boundaries between them.
     */
    private function hashOf(FizzBuzzRequest $request): string
    {
        return hash('sha256', json_encode(
            [$request->int1, $request->int2, $request->limit, $request->str1, $request->str2],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE,
        ), true);
    }

    private function integer(mixed $value): int
    {
        return \is_int($value) ? $value : throw new \UnexpectedValueException('An integer column was expected.');
    }

    private function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \UnexpectedValueException('A text column was expected.');
    }
}
