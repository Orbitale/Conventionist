<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Strict;
use App\State\Registration\RegistrationProcessor;
use App\State\Registration\RegistrationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Réponse à une demande d'inscription. Sans session, elle est identique qu'une inscription ou
 * un compte existe ou non (INS-03, INS-04).
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/public/sessions/{id}/registrations',
            uriVariables: ['id'],
            input: RegisterToSessionInput::class,
            openapi: new Operation(operationId: 'registerToSession', tags: ['Registration'], summary: 'S\'inscrire à une séance (avec ou sans compte)', description: 'Exigences : INS-01, INS-02, INS-03, INS-04, INS-11, CPT-08, SEC-09, SEC-14, SEC-25, NOTIF-02. Conflits (409) : session_full, pending_limit, person_limit, already_registered, registration_blocked.'),
            security: Access::PUBLIC,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: RegistrationProvider::class,
    processor: RegistrationProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class RegistrationReceipt
{
    public function __construct(
        /** `confirmed` (compte connecté) ou `confirmation_sent` (lien envoyé par e-mail). */
        public string $outcome,
        /** Seulement pour un compte connecté. */
        public ?Uuid $registrationId = null,
        /** Seulement en mode démonstration (SEC-19). */
        public ?string $demoLink = null,
    ) {
    }
}
