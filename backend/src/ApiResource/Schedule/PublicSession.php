<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\LocationType;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Séance visible d'un programme publié. Aucune identité autre que le nom affiché des
 * animateurs validés.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/public/events/{slug}/sessions',
            uriVariables: ['slug'],
            openapi: new Operation(operationId: 'listPublicEventSessions', tags: ['Schedule'], summary: 'Programme public d\'un jour (non paginé, 500 séances au plus)', description: 'Exigences : PUB-03, PUB-04, PUB-07, EVT-14, SEC-25, HL-05.'),
            paginationEnabled: false,
            security: Access::PUBLIC,
            parameters: ['day' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date'], required: true), 'type' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['role_playing_game', 'board_game', 'concert', 'talk', 'workshop', 'other']]), 'locationId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'available' => new QueryParameter(schema: ['type' => 'boolean']), 'search' => new QueryParameter(schema: ['type' => 'string'])],
        ),
        new GetCollection(
            uriTemplate: '/public/events/{slug}/locations/{locationId}/sessions',
            uriVariables: ['slug', 'locationId'],
            openapi: new Operation(operationId: 'listPublicLocationSessions', tags: ['Schedule'], summary: 'Programme d\'un emplacement sur tout l\'évènement, sous-emplacements compris', description: 'Exigences : PUB-05, PLAN-12, PROG-R2.'),
            paginationEnabled: false,
            security: Access::PUBLIC,
        ),
        new Get(
            uriTemplate: '/public/sessions/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getPublicSession', tags: ['Schedule'], summary: 'Page publique d\'une séance', description: 'Exigences : PUB-06, INS-01, INS-02, SEC-25, HL-05.'),
            security: Access::PUBLIC,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class PublicSession
{
    /**
     * @param list<string> $hosts
     */
    public function __construct(
        public Uuid $id,
        public string $eventSlug,
        public string $title,
        public ActivityType $activityType,
        public array $hosts,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public Uuid $locationId,
        public string $locationFullName,
        /** Permet de marquer « dans toute la salle » / « dans tout l'étage » (PUB-05). */
        public LocationType $locationType,
        public SessionAccess $access,
        /** Ouverture effective : évènement, séance, ni annulée ni commencée (INS-01). */
        public bool $registrationsOpen,
        public bool $full,
        public int $maxGroupSize,
        public SessionStatus $status,
        public ?string $description = null,
        public ?string $audience = null,
        public ?int $capacity = null,
        /** max(0, jauge − places prises) ; absent si la jauge est illimitée. */
        public ?int $seatsLeft = null,
        public ?string $cancellationReason = null,
    ) {
    }
}
