<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Domain\FizzBuzzRequest;
use App\Http\FizzBuzzRequestParser;
use App\Http\InvalidQueryException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FizzBuzzRequestParser::class)]
#[CoversClass(InvalidQueryException::class)]
final class FizzBuzzRequestParserTest extends TestCase
{
    private const array VALID = ['int1' => '3', 'int2' => '5', 'limit' => '15', 'str1' => 'fizz', 'str2' => 'buzz'];
    private const int MAX_LIMIT = 10000;
    private const int MAX_STRING_LENGTH = 32;

    public function testParsesAValidQuery(): void
    {
        self::assertEquals(new FizzBuzzRequest(3, 5, 15, 'fizz', 'buzz'), $this->parse(self::VALID));
    }

    public function testIgnoresUnknownParameters(): void
    {
        self::assertEquals(new FizzBuzzRequest(3, 5, 15, 'fizz', 'buzz'), $this->parse(self::VALID + ['foo' => ['bar']]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function acceptedValues(): iterable
    {
        yield 'limit of one' => ['limit', '1'];
        yield 'limit at the cap' => ['limit', '10000'];
        yield 'int1 above the limit' => ['int1', '16'];
        yield 'largest PHP integer for int1' => ['int1', (string) \PHP_INT_MAX];
        yield 'largest PHP integer for int2' => ['int2', (string) \PHP_INT_MAX];
        yield 'string of one character' => ['str1', 'a'];
        yield 'string at the cap' => ['str1', str_repeat('a', 32)];
        yield 'multi-byte string at the cap' => ['str2', str_repeat('🐝', 32)];
        yield 'string "0"' => ['str1', '0'];
        yield 'string of one space' => ['str2', ' '];
    }

    #[DataProvider('acceptedValues')]
    public function testAcceptsTheValue(string $field, string $value): void
    {
        $request = $this->parse([$field => $value] + self::VALID);

        $expected = str_starts_with($field, 'str') ? $value : (int) $value;
        self::assertSame($expected, get_object_vars($request)[$field]);
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function rejectedValues(): iterable
    {
        $notAnInteger = 'must be a positive integer, in digits only and without leading zero';
        $tooLarge = 'is too large';
        $length = 'must be 1 to 32 characters long';

        foreach (['int1', 'int2', 'limit'] as $field) {
            foreach ([
                'empty' => '',
                'zero' => '0',
                'negative' => '-3',
                'decimal' => '3.0',
                'leading space' => ' 3',
                'trailing space' => '3 ',
                'trailing line feed' => "3\n",
                'plus sign' => '+3',
                'leading zero' => '03',
                'trailing letters' => '3abc',
                'exponent' => '1e3',
                'hexadecimal' => '0x1A',
                'NUL byte' => "3\0",
                'non-ASCII digit' => '٣',
                'invalid UTF-8' => "\xff",
            ] as $name => $value) {
                yield "$field: $name" => [$field, $value, $notAnInteger];
            }

            yield "$field: array" => [$field, ['3'], 'must be a string'];
            yield "$field: not a string" => [$field, 3, 'must be a string'];
            yield "$field: 30 digits" => [$field, str_repeat('9', 30), $tooLarge];
        }

        // One more than the largest 64-bit integer.
        yield 'int1: largest PHP integer plus one' => ['int1', '9223372036854775808', $tooLarge];
        yield 'limit: above the cap' => ['limit', '10001', 'must be at most 10000'];

        foreach (['str1', 'str2'] as $field) {
            yield "$field: empty" => [$field, '', $length];
            yield "$field: too long" => [$field, str_repeat('a', 33), $length];
            yield "$field: too long in multi-byte characters" => [$field, str_repeat('é', 33), $length];
            yield "$field: array" => [$field, ['fizz'], 'must be a string'];
            yield "$field: invalid UTF-8" => [$field, "a\xff", 'must be valid UTF-8'];
            yield "$field: truncated UTF-8" => [$field, "\xc3", 'must be valid UTF-8'];
            yield "$field: NUL byte" => [$field, "a\0b", 'must not contain control characters'];
            yield "$field: line feed" => [$field, "a\n", 'must not contain control characters'];
            yield "$field: C1 control character" => [$field, "a\u{85}", 'must not contain control characters'];
        }
    }

    #[DataProvider('rejectedValues')]
    public function testRejectsTheValue(string $field, mixed $value, string $message): void
    {
        self::assertSame(
            [['field' => $field, 'message' => $message]],
            $this->violationsOf([$field => $value] + self::VALID),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fields(): iterable
    {
        foreach (array_keys(self::VALID) as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('fields')]
    public function testRequiresTheParameter(string $field): void
    {
        $query = self::VALID;
        unset($query[$field]);

        self::assertSame([['field' => $field, 'message' => 'is required']], $this->violationsOf($query));
    }

    public function testReportsAllViolationsInAFixedOrder(): void
    {
        $violations = $this->violationsOf(['str2' => '', 'limit' => '0', 'int2' => ['5']]);

        self::assertSame(['int1', 'int2', 'limit', 'str1', 'str2'], array_column($violations, 'field'));
    }

    public function testAppliesTheConfiguredCaps(): void
    {
        $parser = new FizzBuzzRequestParser(maxLimit: 10, maxStringLength: 3);

        try {
            $parser->parse(['limit' => '11', 'str1' => 'fizz'] + self::VALID);
            self::fail('The query should have been rejected.');
        } catch (InvalidQueryException $exception) {
            self::assertSame([
                ['field' => 'limit', 'message' => 'must be at most 10'],
                ['field' => 'str1', 'message' => 'must be 1 to 3 characters long'],
                ['field' => 'str2', 'message' => 'must be 1 to 3 characters long'],
            ], $exception->violations);
        }
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function parse(array $query): FizzBuzzRequest
    {
        return new FizzBuzzRequestParser(self::MAX_LIMIT, self::MAX_STRING_LENGTH)->parse($query);
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return list<array{field: string, message: string}>
     */
    private function violationsOf(array $query): array
    {
        try {
            $this->parse($query);
        } catch (InvalidQueryException $exception) {
            return $exception->violations;
        }

        self::fail('The query should have been rejected.');
    }
}
