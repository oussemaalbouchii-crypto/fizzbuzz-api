<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\FizzBuzzRequest;

/**
 * Strict reading of the query string: a value is accepted as written or rejected, never converted.
 */
final readonly class FizzBuzzRequestParser
{
    public function __construct(
        private int $maxLimit,
        private int $maxStringLength,
    ) {
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @throws InvalidQueryException listing every invalid parameter
     */
    public function parse(array $query): FizzBuzzRequest
    {
        $violations = [];

        $int1 = $this->parseInteger($query, 'int1', \PHP_INT_MAX, $violations);
        $int2 = $this->parseInteger($query, 'int2', \PHP_INT_MAX, $violations);
        $limit = $this->parseInteger($query, 'limit', $this->maxLimit, $violations);
        $str1 = $this->parseString($query, 'str1', $violations);
        $str2 = $this->parseString($query, 'str2', $violations);

        if (null === $int1 || null === $int2 || null === $limit || null === $str1 || null === $str2) {
            throw new InvalidQueryException($violations);
        }

        return new FizzBuzzRequest($int1, $int2, $limit, $str1, $str2);
    }

    /**
     * @param array<array-key, mixed>                     $query
     * @param list<array{field: string, message: string}> $violations
     */
    private function parseInteger(array $query, string $field, int $max, array &$violations): ?int
    {
        $value = $this->readString($query, $field, $violations);

        if (null === $value) {
            return null;
        }

        // "\z" and not "$", which would accept a trailing line feed.
        if (1 !== preg_match('/^[1-9][0-9]*\z/', $value)) {
            return $this->reject($violations, $field, 'must be a positive integer, in digits only and without leading zero');
        }

        // Fails when the number does not fit in a PHP integer.
        $integer = filter_var($value, \FILTER_VALIDATE_INT);

        if (!\is_int($integer)) {
            return $this->reject($violations, $field, 'is too large');
        }

        if ($integer > $max) {
            return $this->reject($violations, $field, \sprintf('must be at most %d', $max));
        }

        return $integer;
    }

    /**
     * @param array<array-key, mixed>                     $query
     * @param list<array{field: string, message: string}> $violations
     */
    private function parseString(array $query, string $field, array &$violations): ?string
    {
        $value = $this->readString($query, $field, $violations);

        if (null === $value) {
            return null;
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            return $this->reject($violations, $field, 'must be valid UTF-8');
        }

        $length = mb_strlen($value, 'UTF-8');

        if ($length < 1 || $length > $this->maxStringLength) {
            return $this->reject($violations, $field, \sprintf('must be 1 to %d characters long', $this->maxStringLength));
        }

        if (1 === preg_match('/\p{Cc}/u', $value)) {
            return $this->reject($violations, $field, 'must not contain control characters');
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed>                     $query
     * @param list<array{field: string, message: string}> $violations
     */
    private function readString(array $query, string $field, array &$violations): ?string
    {
        if (!\array_key_exists($field, $query)) {
            return $this->reject($violations, $field, 'is required');
        }

        $value = $query[$field];

        return \is_string($value) ? $value : $this->reject($violations, $field, 'must be a string');
    }

    /**
     * @param list<array{field: string, message: string}> $violations
     */
    private function reject(array &$violations, string $field, string $message): null
    {
        $violations[] = ['field' => $field, 'message' => $message];

        return null;
    }
}
