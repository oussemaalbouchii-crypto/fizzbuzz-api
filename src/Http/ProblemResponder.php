<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds RFC 9457 "problem details" responses.
 */
final class ProblemResponder
{
    /**
     * @param array<array-key, mixed> $headers
     * @param array<string, mixed>    $extensions additional members of the problem object
     */
    public function respond(int $status, string $detail, array $headers = [], array $extensions = []): JsonResponse
    {
        return new JsonResponse(
            [
                // No documentation page per problem type: the status says it all.
                'type' => 'about:blank',
                'title' => Response::$statusTexts[$status] ?? 'Error',
                'status' => $status,
                'detail' => $detail,
                ...$extensions,
            ],
            $status,
            ['Content-Type' => 'application/problem+json'] + $headers,
        );
    }
}
