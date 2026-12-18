<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\VersionInput;
use App\Entity\Enum\RegistrationStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Registration\RegistrationProcessor;
use App\State\Registration\RegistrationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Inscription vue par son titulaire.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/registrations',
            openapi: new Operation(operationId: 'listMyRegistrations', tags: ['Registration'], summary: 'Mes inscriptions', description: 'Exigences : INS-06, CPT-07, EVT-11, HL-05.'),
            security: Access::USER,
            parameters: ['eventId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'period' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['upcoming', 'past']])],
        ),
        new Get(
            uriTemplate: '/me/registrations/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getMyRegistration', tags: ['Registration'], summary: 'Lire une de mes inscriptions', description: 'Exigences : INS-06.'),
            security: Access::REGISTRATION_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/me/registrations/{id}',
            uriVariables: ['id'],
            input: UpdateMyRegistrationInput::class,
            openapi: new Operation(operationId: 'updateMyRegistration', tags: ['Registration'], summary: 'Modifier mon inscription', description: 'Exigences : INS-07, SEC-14. Conflits (409) : session_full, session_started, stale_object.'),
            security: Access::REGISTRATION_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/me/registrations/{id}/cancel',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'cancelMyRegistration', tags: ['Registration'], summary: 'Annuler mon inscription', description: 'Exigences : INS-07. Conflits (409) : session_started, stale_object.'),
            security: Access::REGISTRATION_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: RegistrationProvider::class,
    processor: RegistrationProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MyRegistration
{
    /**
     * @param list<string> $companions
     */
    public function __construct(
        public Uuid $id,
        public Uuid $sessionId,
        public string $sessionTitle,
        public Uuid $eventId,
        public string $eventName,
        public string $eventSlug,
        public bool $eventAvailable,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $timezone,
        public string $locationFullName,
        public string $name,
        public int $partySize,
        /** Personnes au plus dans une inscription à cette séance (INS-01). */
        public int $maxGroupSize,
        public array $companions,
        public RegistrationStatus $status,
        public bool $editable,
        public int $version,
        public ?string $cancellationReason = null,
        /** Message aux inscrits de la séance (PROG-06). */
        public ?string $attendeeMessage = null,
    ) {
    }
}
