<?php

declare(strict_types=1);

namespace App\Http;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Answers 200 as long as the application runs: "/fizzbuzz" does not need the database, so its
 * outage must not take the instance out of service. The body reports it.
 */
#[Route('/health', name: 'health', methods: ['GET'])]
final readonly class HealthController
{
    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): JsonResponse
    {
        try {
            $this->connection->executeQuery('SELECT 1');
        } catch (\Throwable $exception) {
            $this->logger->warning('The database cannot be reached.', ['exception' => $exception]);

            return new JsonResponse(['status' => 'degraded', 'database' => 'down']);
        }

        return new JsonResponse(['status' => 'ok', 'database' => 'up']);
    }
}
