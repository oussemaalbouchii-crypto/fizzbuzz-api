<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * No response of this API may be stored by a cache.
 */
#[AsEventListener(event: KernelEvents::RESPONSE)]
final class NoStoreListener
{
    public function __invoke(ResponseEvent $event): void
    {
        $event->getResponse()->headers->set('Cache-Control', 'no-store');
    }
}
