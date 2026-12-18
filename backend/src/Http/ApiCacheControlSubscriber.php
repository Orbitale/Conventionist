<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * SEC-18 : toute réponse de `/api` porte `Cache-Control: no-store`, sauf si l'opération a
 * explicitement déclaré une réponse publique (fichiers publics : `public, immutable`).
 */
final class ApiCacheControlSubscriber
{
    #[AsEventListener(priority: -1024)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !str_starts_with($event->getRequest()->getPathInfo(), '/api')) {
            return;
        }

        $response = $event->getResponse();
        if ($response->headers->hasCacheControlDirective('public')) {
            return;
        }

        $response->headers->set('Cache-Control', 'no-store');
    }
}
