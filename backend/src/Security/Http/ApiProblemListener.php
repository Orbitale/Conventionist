<?php

declare(strict_types=1);

namespace App\Security\Http;

use ApiPlatform\Metadata\HttpOperation;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;

/**
 * Rend les erreurs de la couche de sécurité en `application/problem+json` avec un `code` stable.
 */
final readonly class ApiProblemListener
{
    public function __construct(private DenialReason $denialReason, private Security $security)
    {
    }

    /**
     * Avant le pare-feu (priorité 1) : pour un compte connecté, un refus sur une opération
     * « confidentielle » (`Deny::AS_NOT_FOUND`) ou sur un objet inconnu devient un 404 (SEC-03).
     * Un anonyme reçoit toujours 401 : la réponse ne dépend pas de l'existence de l'objet.
     */
    #[AsEventListener(priority: 2)]
    public function hideConfidentialObjects(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();
        if (!$throwable instanceof AccessDeniedException && !$throwable instanceof AccessDeniedHttpException) {
            return;
        }

        if (null === $this->security->getUser()) {
            return;
        }

        // Le motif « ré-authentification » n'est posé qu'une fois le droit sur l'objet accordé
        // (`… and is_granted('RECENT_AUTH')`) : le dire ne révèle rien, et l'interface en a besoin
        // pour redemander le mot de passe (SEC-24).
        if (DenialReason::REAUTHENTICATION_REQUIRED === $this->denialReason->get()) {
            return;
        }

        $attributes = $event->getRequest()->attributes;
        $operation = $attributes->get('_api_operation');
        if (true === $attributes->get(Deny::SUBJECT_MISSING)
            || ($operation instanceof HttpOperation && 404 === ($operation->getExtraProperties()[Deny::KEY] ?? null))) {
            $event->setThrowable(new NotFoundHttpException('Not Found'));
        }
    }

    /**
     * Après le pare-feu : erreurs à code stable, refus d'accès motivés, champs inconnus (SEC-06).
     */
    #[AsEventListener(priority: 0)]
    public function render(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api')) {
            return;
        }

        $throwable = $event->getThrowable();
        for ($inner = $throwable; null !== $inner; $inner = $inner->getPrevious()) {
            if ($inner instanceof ApiProblemException) {
                $event->setResponse(ProblemResponse::fromException($inner));

                return;
            }
            if ($inner instanceof ExtraAttributesException) {
                $event->setResponse(ProblemResponse::create(400, 'unknown_field', 'Champ inconnu ou non autorisé.', ['fields' => $inner->getExtraAttributes()]));

                return;
            }
        }

        // Tous les 404 de l'API ont le même corps, qu'ils viennent d'un refus masqué, d'un objet
        // absent ou d'une route inconnue (SEC-03) — et jamais de trace, même en mode débogage.
        if ($throwable instanceof NotFoundHttpException) {
            $event->setResponse(ProblemResponse::create(404, 'not_found', 'Introuvable.'));

            return;
        }

        if ($throwable instanceof AccessDeniedHttpException) {
            $event->setResponse(ProblemResponse::create(403, $this->denialReason->get() ?? 'access_denied', 'Accès refusé.'));
        }
    }
}
