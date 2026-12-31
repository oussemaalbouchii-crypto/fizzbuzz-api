<?php

declare(strict_types=1);

namespace App\Http;

use App\Stats\DatabaseUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Renders every exception as a problem response, without any detail taken from the exception, except
 * the violations of an invalid query.
 *
 * The priority puts it before the error listener of Symfony: setting a response stops the
 * propagation, so that listener neither renders its HTML pages nor logs client errors as errors.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 16)]
final readonly class ExceptionListener
{
    public function __construct(
        private ProblemResponder $problemResponder,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        [$status, $headers] = match (true) {
            $exception instanceof HttpExceptionInterface => [$exception->getStatusCode(), $exception->getHeaders()],
            $exception instanceof DatabaseUnavailableException => [503, ['Retry-After' => (string) $exception->retryAfter]],
            default => [500, []],
        };

        if ($status >= 500) {
            $this->logger->error('Request failed with an exception.', ['exception' => $exception]);
        }

        $event->setResponse($exception instanceof InvalidQueryException
            ? $this->problemResponder->respond($status, $exception->getMessage(), $headers, ['errors' => $exception->violations])
            : $this->problemResponder->respond($status, $this->detailOf($status), $headers));
    }

    private function detailOf(int $status): string
    {
        return match (true) {
            404 === $status => 'The requested resource does not exist.',
            405 === $status => 'This method is not allowed for this resource.',
            429 === $status => 'Too many requests, retry later.',
            503 === $status => 'The statistics are temporarily unavailable.',
            $status >= 500 => 'An unexpected error occurred.',
            default => 'The request could not be processed.',
        };
    }
}
