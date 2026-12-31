<?php

declare(strict_types=1);

namespace App\Http;

use App\Stats\RequestStatsRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/stats', name: 'stats', methods: ['GET'])]
final readonly class StatsController
{
    public function __construct(private RequestStatsRepository $repository)
    {
    }

    public function __invoke(): JsonResponse
    {
        $top = $this->repository->findMostFrequent();

        return JsonResponse::fromJsonString(json_encode(
            [
                'request' => null === $top ? null : [
                    'int1' => $top->request->int1,
                    'int2' => $top->request->int2,
                    'limit' => $top->request->limit,
                    'str1' => $top->request->str1,
                    'str2' => $top->request->str2,
                ],
                'hits' => $top->hits ?? 0,
            ],
            JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
        ));
    }
}
