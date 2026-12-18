<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\Acknowledgement;
use App\ApiResource\Common\TokenInput;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Security\Http\Strict;
use App\State\Registration\RegistrationLinkProcessor;
use App\State\Registration\RegistrationLinkProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Inscription lue par son lien signé (confirmation ou gestion) : uniquement cet objet
 * (SEC-17).
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/public/registration-links/view',
            status: 200,
            input: TokenInput::class,
            openapi: new Operation(operationId: 'viewRegistrationByLink', tags: ['Registration'], summary: 'Lire une inscription par son lien signé', description: 'Exigences : INS-03, INS-07, SEC-13, SEC-17.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/registration-links/confirm',
            status: 200,
            input: TokenInput::class,
            openapi: new Operation(operationId: 'confirmRegistrationByLink', tags: ['Registration'], summary: 'Confirmer une inscription faite sans compte', description: 'Exigences : INS-03, CPT-08, SEC-14, SEC-17. Conflits (409) : person_limit, already_registered, registration_blocked, invalid_state, session_full.'),
            security: Access::PUBLIC,
            read: true,
        ),
        new Post(
            uriTemplate: '/public/registration-links/update',
            status: 200,
            input: UpdateRegistrationByLinkInput::class,
            openapi: new Operation(operationId: 'updateRegistrationByLink', tags: ['Registration'], summary: 'Modifier une inscription par son lien de gestion', description: 'Exigences : INS-07, SEC-17. Conflits (409) : session_full, session_started.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/registration-links/cancel',
            status: 200,
            input: TokenInput::class,
            openapi: new Operation(operationId: 'cancelRegistrationByLink', tags: ['Registration'], summary: 'Annuler une inscription par son lien de gestion', description: 'Exigences : INS-07, SEC-17. Conflits (409) : session_started.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/registration-links/recover',
            status: 202,
            output: Acknowledgement::class,
            input: RecoverLinksInput::class,
            openapi: new Operation(operationId: 'recoverRegistrationLinks', tags: ['Registration'], summary: 'Retrouver mes inscriptions : renvoi des liens de gestion à l\'adresse', description: 'Exigences : INS-10, INS-04, SEC-29.'),
            security: Access::PUBLIC,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: RegistrationLinkProvider::class,
    processor: RegistrationLinkProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class RegistrationByLink
{
    /**
     * @param list<string> $companions
     */
    public function __construct(
        public SignedLinkPurpose $purpose,
        public Uuid $sessionId,
        public string $sessionTitle,
        public string $eventName,
        public string $eventSlug,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $timezone,
        public string $locationFullName,
        public string $name,
        public int $partySize,
        public array $companions,
        public RegistrationStatus $status,
        public int $maxGroupSize,
        /** Faux une fois la séance commencée ou l'inscription annulée. */
        public bool $editable,
        public ?\DateTimeImmutable $confirmBefore = null,
        public ?int $seatsLeft = null,
    ) {
    }
}
