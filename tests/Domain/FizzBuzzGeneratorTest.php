<?php

declare(strict_types=1);

namespace App\Tests\Domain;

use App\Domain\FizzBuzzGenerator;
use App\Domain\FizzBuzzRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FizzBuzzGenerator::class)]
final class FizzBuzzGeneratorTest extends TestCase
{
    /**
     * @return iterable<string, array{FizzBuzzRequest, list<string>}>
     */
    public static function sequences(): iterable
    {
        yield 'classic fizz-buzz' => [
            new FizzBuzzRequest(3, 5, 15, 'fizz', 'buzz'),
            ['1', '2', 'fizz', '4', 'buzz', 'fizz', '7', '8', 'fizz', 'buzz', '11', 'fizz', '13', '14', 'fizzbuzz'],
        ];
        yield 'limit of one' => [new FizzBuzzRequest(3, 5, 1, 'fizz', 'buzz'), ['1']];
        yield 'same divisor twice' => [new FizzBuzzRequest(2, 2, 4, 'a', 'b'), ['1', 'ab', '3', 'ab']];
        yield 'int1 above the limit' => [new FizzBuzzRequest(10, 2, 3, 'a', 'b'), ['1', 'b', '3']];
        yield 'int1 of one replaces every number' => [new FizzBuzzRequest(1, 2, 3, 'a', 'b'), ['a', 'ab', 'a']];
        yield 'multi-byte strings' => [new FizzBuzzRequest(2, 3, 6, 'fïzz', '🐝'), ['1', 'fïzz', '🐝', 'fïzz', '5', 'fïzz🐝']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('sequences')]
    public function testGeneratesTheSequence(FizzBuzzRequest $request, array $expected): void
    {
        self::assertSame($expected, new FizzBuzzGenerator()->generate($request));
    }

    public function testReturnsAsManyItemsAsTheLimit(): void
    {
        $result = new FizzBuzzGenerator()->generate(new FizzBuzzRequest(3, 5, 1000, 'fizz', 'buzz'));

        self::assertCount(1000, $result);
        self::assertSame(range(0, 999), array_keys($result));
    }
}
