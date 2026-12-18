<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use App\ApiResource\Common\Access;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;
use App\State\Schedule\SessionProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Séance vue par les gestionnaires de l'évènement.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/sessions',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventSessions', tags: ['Schedule'], summary: 'Séances d\'un évènement, avec places prises et jauge', description: 'Exigences : PROG-01, PROG-06, PROG-11, INS-08, HL-05.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['day' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date']), 'status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['planned', 'cancelled']]), 'locationId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'search' => new QueryParameter(schema: ['type' => 'string'])],
        ),
        new Get(
            uriTemplate: '/sessions/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getSession', tags: ['Schedule'], summary: 'Lire une séance', description: 'Exigences : PROG-06.'),
            security: Access::SESSION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/time-slots/{id}/organization-session',
            uriVariables: ['id'],
            status: 201,
            input: CreateOrganizationSessionInput::class,
            openapi: new Operation(operationId: 'createOrganizationSession', tags: ['Schedule'], summary: 'Créer une activité de l\'organisation et la placer sur le créneau', description: 'Exigences : PROG-05, PROG-R6. Conflits (409) : slot_filled.'),
            security: Access::TIME_SLOT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/time-slots/{id}/place-organization-activity',
            uriVariables: ['id'],
            status: 201,
            input: PlaceOrganizationActivityInput::class,
            openapi: new Operation(operationId: 'placeOrganizationActivity', tags: ['Schedule'], summary: 'Placer une activité de l\'organisation existante sur le créneau', description: 'Exigences : PROG-05, SEC-07. Conflits (409) : slot_filled.'),
            security: Access::TIME_SLOT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/sessions/{id}/settings',
            uriVariables: ['id'],
            input: UpdateSessionSettingsInput::class,
            openapi: new Operation(operationId: 'updateSessionSettings', tags: ['Schedule'], summary: 'Modifier les réglages d\'une séance', description: 'Exigences : PROG-06, PROG-07. Conflits (409) : capacity_below_taken, confirmation_required, stale_object.'),
            security: Access::SESSION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/sessions/{id}/move',
            uriVariables: ['id'],
            status: 200,
            input: MoveSessionInput::class,
            openapi: new Operation(operationId: 'moveSession', tags: ['Schedule'], summary: 'Déplacer une séance vers un créneau vide', description: 'Exigences : PROG-08, PROG-R5, NOTIF-04. Conflits (409) : slot_filled, session_started, assignment_overlap, stale_object.'),
            security: Access::SESSION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/sessions/{id}/cancel',
            uriVariables: ['id'],
            status: 200,
            input: CancelSessionInput::class,
            openapi: new Operation(operationId: 'cancelSession', tags: ['Schedule'], summary: 'Annuler une séance', description: 'Exigences : PROG-09, NOTIF-04, BENO-R2. Conflits (409) : session_started, stale_object.'),
            security: Access::SESSION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Get(
            uriTemplate: '/events/{id}/exports/schedule',
            uriVariables: ['id'],
            outputFormats: ['csv' => ['text/csv']],
            output: false,
            openapi: new Operation(operationId: 'exportEventSchedule', tags: ['Schedule'], responses: ['200' => new Response(description: 'Fichier', content: new \ArrayObject(['text/csv' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary']))]))], summary: 'Export CSV du programme', description: 'Exigences : PROG-11, SEC-08.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
            parameters: ['day' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date']), 'locationId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    processor: SessionProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class SessionForManager
{
    /**
     * @param list<string> $hosts
     */
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public Uuid $activityId,
        public string $title,
        public ActivityType $activityType,
        public array $hosts,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public Uuid $locationId,
        public string $locationFullName,
        public SessionAccess $access,
        public bool $registrationsOpen,
        public int $maxGroupSize,
        public bool $visible,
        public SessionStatus $status,
        public int $seatsTaken,
        public int $registrationCount,
        public int $version,
        /** Absent pour une séance annulée. */
        public ?Uuid $timeSlotId = null,
        public ?Uuid $proposalId = null,
        public ?string $description = null,
        public ?string $audience = null,
        public ?int $capacity = null,
        public ?string $attendeeMessage = null,
        public ?string $cancellationReason = null,
    ) {
    }
}
