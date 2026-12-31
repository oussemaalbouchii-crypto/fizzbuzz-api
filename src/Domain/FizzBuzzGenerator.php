<?php

declare(strict_types=1);

namespace App\Domain;

final class FizzBuzzGenerator
{
    /**
     * The numbers from 1 to the limit, multiples of int1 replaced by str1, multiples of int2 by
     * str2, and multiples of both by str1 followed by str2.
     *
     * @return list<string>
     */
    public function generate(FizzBuzzRequest $request): array
    {
        // Built once, so that all the items share the same string.
        $both = $request->str1.$request->str2;
        $sequence = [];

        for ($number = 1; $number <= $request->limit; ++$number) {
            $first = 0 === $number % $request->int1;
            $second = 0 === $number % $request->int2;

            $sequence[] = match (true) {
                $first && $second => $both,
                $first => $request->str1,
                $second => $request->str2,
                default => (string) $number,
            };
        }

        return $sequence;
    }
}
