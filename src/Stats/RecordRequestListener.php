<?php

declare(strict_types=1);

namespace App\Stats;

use App\Domain\FizzBuzzRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Counts the request once its response is sent: the client does not wait for the database, and a
 * database failure cannot change what it received.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final readonly class RecordRequestListener
{
    public function __construct(
        private RequestStatsRepository $repository,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        $request = $event->getRequest()->attributes->get('fizzbuzz_request');

        // A terminate event is always about the main request. HEAD reaches the GET route too, but it is the
        // method of probes and link checkers, which must not move the statistics.
        if (!$request instanceof FizzBuzzRequest || !$event->getRequest()->isMethod('GET') || 200 !== $event->getResponse()->getStatusCode()) {
            return;
        }

        try {
            $this->repository->record($request);
        } catch (\Throwable $exception) {
            $this->logger->error('The request could not be recorded in the statistics.', [
                'int1' => $request->int1,
                'int2' => $request->int2,
                'limit' => $request->limit,
                'str1' => $request->str1,
                'str2' => $request->str2,
                'exception' => $exception,
            ]);
        }
    }
}
