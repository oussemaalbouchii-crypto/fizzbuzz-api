<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turns the trailing-slash redirection of the router into a 404: its body is HTML, and it is not an
 * exception. No setting disables it, and this application declares no redirection of its own.
 *
 * The priority is just below the one of the router listener (32), which picks the controller.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 31)]
final class TrailingSlashListener
{
    public function __invoke(RequestEvent $event): void
    {
        if (RedirectController::class.'::urlRedirectAction' === $event->getRequest()->attributes->get('_controller')) {
            throw new NotFoundHttpException();
        }
    }
}
