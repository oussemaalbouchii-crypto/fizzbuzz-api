<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Gives every request an id, returned in "X-Request-Id" and written in its log records. The id sent
 * by the client or its proxy is kept, when it is safe to repeat in a header and in a log.
 */
final readonly class RequestIdListener
{
    private const string HEADER = 'X-Request-Id';
    private const string ATTRIBUTE = 'request_id';

    public function __construct(private RequestIdProcessor $processor)
    {
    }

    // Before the router and the request validation of Symfony, so that their logs carry the id.
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 1024)]
    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->processor->requestId = $this->idOf($event->getRequest());
        }
    }

    // A request can fail before "onRequest" ran: the logs of that failure need the id too.
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 1024)]
    public function onException(ExceptionEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->processor->requestId = $this->idOf($event->getRequest());
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getResponse()->headers->set(self::HEADER, $this->idOf($event->getRequest()));
        }
    }

    private function idOf(Request $request): string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);

        if (\is_string($id)) {
            return $id;
        }

        $id = $request->headers->get(self::HEADER);

        // "\z" and not "$", which would accept a trailing line feed.
        if (null === $id || 1 !== preg_match('/^[A-Za-z0-9._-]{1,128}\z/', $id)) {
            $id = bin2hex(random_bytes(16));
        }

        $request->attributes->set(self::ATTRIBUTE, $id);

        return $id;
    }
}
