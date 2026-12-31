<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Limits the number of requests of each client address, on the routes of the API only.
 *
 * A limiter that fails lets the request through: a full or broken directory must not stop the API.
 */
final readonly class RateLimitListener
{
    private const array LIMITED_ROUTES = ['fizzbuzz', 'stats'];
    private const string ATTRIBUTE = 'rate_limit';

    /**
     * A closure, so that a limiter that cannot even be built fails inside the "try".
     *
     * @param \Closure(): RateLimiterFactoryInterface $limiterFactory
     */
    public function __construct(
        #[AutowireServiceClosure('limiter.api')]
        private \Closure $limiterFactory,
        private LoggerInterface $logger,
    ) {
    }

    // After the router (32) and TrailingSlashListener (31): the route is known, unknown ones have
    // already failed, and the controller has not run.
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 30)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !\in_array($request->attributes->get('_route'), self::LIMITED_ROUTES, true)) {
            return;
        }

        try {
            $rateLimit = ($this->limiterFactory)()->create($request->getClientIp() ?? 'unknown')->consume();
        } catch (\Throwable $exception) {
            $this->logger->error('The rate limiter failed: the request is not limited.', ['exception' => $exception]);

            return;
        }

        if (!$rateLimit->isAccepted()) {
            $retryAfter = max(1, $rateLimit->getRetryAfter()->getTimestamp() - time());

            throw new TooManyRequestsHttpException($retryAfter, headers: $this->headersOf($rateLimit));
        }

        $request->attributes->set(self::ATTRIBUTE, $rateLimit);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $rateLimit = $event->getRequest()->attributes->get(self::ATTRIBUTE);

        if ($rateLimit instanceof RateLimit) {
            $event->getResponse()->headers->add($this->headersOf($rateLimit));
        }
    }

    /**
     * @return array<string, string>
     */
    private function headersOf(RateLimit $rateLimit): array
    {
        return [
            'RateLimit-Limit' => (string) $rateLimit->getLimit(),
            'RateLimit-Remaining' => (string) max(0, $rateLimit->getRemainingTokens()),
        ];
    }
}
