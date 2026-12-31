<?php

declare(strict_types=1);

namespace App\Http;

use App\Stats\DatabaseCircuitBreaker;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\ConnectionException;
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
        private DatabaseCircuitBreaker $breaker,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): JsonResponse
    {
        // While the circuit is open, the probe answers at once instead of waiting for the database.
        if ($this->breaker->remainingSeconds() > 0) {
            return self::down();
        }

        try {
            $this->connection->executeQuery('SELECT 1');
        } catch (DbalException $exception) {
            // Without the trace: probes repeat this every few seconds for as long as the outage lasts.
            $this->logger->warning('The database check failed.', [
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            if ($exception instanceof ConnectionException) {
                $this->breaker->open($exception);
            }

            return self::down();
        }

        return new JsonResponse(['status' => 'ok', 'database' => 'up']);
    }

    private static function down(): JsonResponse
    {
        return new JsonResponse(['status' => 'degraded', 'database' => 'down']);
    }
}
