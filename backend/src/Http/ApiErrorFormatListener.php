<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Toute erreur sous `/api` est rendue en `application/problem+json` (ARCHITECTURE §3.2), y compris
 * hors d'une opération d'API Platform (route inconnue, méthode refusée) : jamais de page HTML
 * (SEC-18).
 */
final class ApiErrorFormatListener
{
    // Avant l'écouteur d'erreurs du noyau (-128), après la journalisation.
    #[AsEventListener(priority: -100)]
    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/api') || $request->attributes->has('_api_operation')) {
            return;
        }

        $request->setFormat('jsonproblem', ['application/problem+json']);
        $request->setRequestFormat('jsonproblem');
    }
}
