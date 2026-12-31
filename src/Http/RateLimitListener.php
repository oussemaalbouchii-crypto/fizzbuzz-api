<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Cache\CacheException;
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
 * Limits the number of requests of each client, on the routes of the API only. A client is an IPv4
 * address, or the /64 of an IPv6 one, which is what a single subscriber usually gets.
 *
 * A limiter whose storage fails lets the request through: it must not stop the API. A limiter that is
 * misconfigured does not: that would silently remove the limit.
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
            $rateLimit = ($this->limiterFactory)()->create(self::keyOf($request->getClientIp() ?? 'unknown'))->consume();
        } catch (CacheException $exception) {
            $this->logger->error('The rate limiter storage failed: the request is not limited.', ['exception' => $exception]);

            return;
        } catch (\InvalidArgumentException $exception) {
            // Thrown for a limit below 1. A value that is not a number fails before, with its own message.
            throw new \LogicException('RATE_LIMIT_PER_MINUTE must be a positive integer.', previous: $exception);
        }

        if (!$rateLimit->isAccepted()) {
            $retryAfter = max(1, $rateLimit->getRetryAfter()->getTimestamp() - time());

            throw new TooManyRequestsHttpException($retryAfter, headers: $this->headersOf($rateLimit));
        }

        $request->attributes->set(self::ATTRIBUTE, $rateLimit);
    }

    public static function keyOf(string $address): string
    {
        $binary = false !== filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) ? (string) inet_pton($address) : '';

        if (16 !== \strlen($binary)) {
            return $address;
        }

        // An IPv4 address written as IPv6: by /64, all of them would share one limit.
        if (str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($binary, 12));
        }

        return inet_ntop(substr($binary, 0, 8).str_repeat("\0", 8)).'/64';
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
