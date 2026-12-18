<?php

declare(strict_types=1);

namespace App\Security\Http;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Account\Session\Transport;
use App\Security\Session\SessionCookie;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Règles de transport de SEC-13, appliquées avant le pare-feu à toute requête sous `/api` :
 *
 *  - cookie ET `Authorization` → 400 `ambiguous_credentials` (jamais les deux) ;
 *  - `X-Conventionist-Client` vaut `web` ou `app` ; il est obligatoire dès que la requête porte un
 *    identifiant de session ou n'est pas une lecture (`GET` / `HEAD`) ; un cookie exige `web`,
 *    un jeton `Bearer` exige `app` ;
 *  - client `web`, méthode autre que `GET` / `HEAD` (cookie présent ou non : la connexion aussi est
 *    protégée) : `Origin` présent, différent de `null` et dans la liste exacte, et
 *    `Content-Type: application/json` (`multipart/form-data` pour les seules opérations d'envoi de
 *    fichier) — sinon 403 `csrf_rejected`.
 *
 * Seule tolérance : une lecture anonyme sans en-tête client (sonde de santé, première lecture de
 * `/api/instance` par un outil).
 */
final readonly class ClientRequestGuard
{
    public const string CLIENT_HEADER = 'X-Conventionist-Client';
    public const string TRANSPORT_ATTRIBUTE = '_conventionist_transport';

    public function __construct(
        private AllowedOrigins $allowedOrigins,
        private ResourceMetadataCollectionFactoryInterface $metadata,
    ) {
    }

    // Après le routeur (32), avant le pare-feu (8).
    #[AsEventListener(priority: 16)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !str_starts_with($request->getPathInfo(), '/api') || $request->isMethod('OPTIONS')) {
            return;
        }

        $hasCookie = $request->cookies->has(SessionCookie::NAME);
        $hasBearer = $request->headers->has('Authorization');
        if ($hasCookie && $hasBearer) {
            throw ApiProblemException::badRequest('ambiguous_credentials', 'Une requête est authentifiée par cookie ou par jeton, jamais les deux.');
        }

        $header = $request->headers->get(self::CLIENT_HEADER);
        $transport = null === $header ? null : Transport::tryFrom($header);
        if (null !== $header && null === $transport) {
            throw ApiProblemException::badRequest('invalid_client_header', 'X-Conventionist-Client doit valoir « web » ou « app ».');
        }

        $safe = $request->isMethodSafe();

        if ($hasCookie && Transport::Web !== $transport) {
            throw ApiProblemException::forbidden('csrf_rejected', 'Une requête par cookie exige l\'en-tête X-Conventionist-Client: web.');
        }
        if ($hasBearer && Transport::App !== $transport) {
            throw ApiProblemException::badRequest('client_mismatch', 'Un jeton Bearer exige l\'en-tête X-Conventionist-Client: app.');
        }
        if (null === $transport) {
            if ($safe) {
                return;
            }
            throw ApiProblemException::badRequest('client_header_required', 'L\'en-tête X-Conventionist-Client est obligatoire.');
        }

        $request->attributes->set(self::TRANSPORT_ATTRIBUTE, $transport);

        if (Transport::Web === $transport && !$safe) {
            if (!$this->allowedOrigins->contains($request->headers->get('Origin'))) {
                throw ApiProblemException::forbidden('csrf_rejected', 'Origine absente ou non autorisée.');
            }
            if (!$this->hasAcceptedContentType($request)) {
                throw ApiProblemException::forbidden('csrf_rejected', 'Content-Type non accepté.');
            }
        }
    }

    private function hasAcceptedContentType(Request $request): bool
    {
        $contentType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));
        if ('application/json' === $contentType) {
            return true;
        }

        return 'multipart/form-data' === $contentType && $this->acceptsMultipart($request);
    }

    private function acceptsMultipart(Request $request): bool
    {
        $resourceClass = $request->attributes->get('_api_resource_class');
        $operationName = $request->attributes->get('_api_operation_name');
        if (!\is_string($resourceClass) || !\is_string($operationName)) {
            return false;
        }

        try {
            $operation = $this->metadata->create($resourceClass)->getOperation($operationName);
        } catch (\Throwable) {
            return false;
        }

        return $operation instanceof HttpOperation && \array_key_exists('multipart', $operation->getInputFormats() ?? []);
    }
}
