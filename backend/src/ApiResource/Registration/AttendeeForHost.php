<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\ReasonInput;
use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Registration\RegistrationProcessor;
use App\State\Registration\RegistrationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Inscrit vu par l'animateur : nom, effectif et présence seulement (annexe B).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/sessions/{id}/attendees',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listSessionAttendees', tags: ['Registration'], summary: 'Inscrits de ma séance (nom, effectif, présence)', description: 'Exigences : PROP-10.'),
            security: Access::SESSION_HOST,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['pending', 'confirmed', 'cancelled', 'cancelled_by_organizer']])],
        ),
        new Post(
            uriTemplate: '/sessions/{id}/attendees',
            uriVariables: ['id'],
            input: AddAttendeeInput::class,
            openapi: new Operation(operationId: 'addAttendeeOnSite', tags: ['Registration'], summary: 'Ajouter une inscription sur place', description: 'Exigences : PROP-10, SEC-14. Conflits (409) : session_full.'),
            security: Access::SESSION_ATTENDEES_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/attendees/{id}/cancel',
            uriVariables: ['id'],
            status: 200,
            input: ReasonInput::class,
            openapi: new Operation(operationId: 'cancelAttendee', tags: ['Registration'], summary: 'Annuler une inscription de ma séance', description: 'Exigences : PROP-10, NOTIF-09.'),
            security: Access::ATTENDEE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/attendees/{id}/check-in',
            uriVariables: ['id'],
            status: 200,
            input: AttendanceInput::class,
            openapi: new Operation(operationId: 'checkInAttendee', tags: ['Registration'], summary: 'Pointer la présence d\'un inscrit', description: 'Exigences : PROP-10.'),
            security: Access::ATTENDEE_MANAGE,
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
final readonly class AttendeeForHost
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public int $partySize,
        public RegistrationStatus $status,
        public bool $attended,
        public RegistrationOrigin $origin,
    ) {
    }
}
