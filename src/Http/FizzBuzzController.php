<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\FizzBuzzGenerator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/fizzbuzz', name: 'fizzbuzz', methods: ['GET'])]
final readonly class FizzBuzzController
{
    public function __construct(
        private FizzBuzzRequestParser $parser,
        private FizzBuzzGenerator $generator,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $fizzBuzzRequest = $this->parser->parse($request->query->all());
        // Lets listeners know which sequence was served, without parsing the query again.
        $request->attributes->set('fizzbuzz_request', $fizzBuzzRequest);

        // Encoded here: changing the options of a JsonResponse would decode and encode the body again.
        // Unicode as it is: escaped, one emoji takes 12 bytes instead of 4.
        return JsonResponse::fromJsonString(json_encode(
            $this->generator->generate($fizzBuzzRequest),
            JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
        ));
    }
}
