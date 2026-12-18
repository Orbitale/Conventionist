<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\VersionInput;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;
use App\State\Schedule\SessionProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Page « Ma séance » (PROP-09), et ouverture ou fermeture des inscriptions (PROP-10).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/sessions',
            openapi: new Operation(operationId: 'listMySessions', tags: ['Schedule'], summary: 'Mes séances (animateur)', description: 'Exigences : PROP-01, PROP-09, HL-05.'),
            security: Access::USER,
            parameters: ['eventId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
        new Get(
            uriTemplate: '/sessions/{id}/host-view',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getSessionForHost', tags: ['Schedule'], summary: 'Ma séance', description: 'Exigences : PROP-09.'),
            security: Access::SESSION_HOST,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        // Permises aussi à un animateur : une seule forme de sortie pour tous, la sienne (SEC-05).
        new Post(
            uriTemplate: '/sessions/{id}/open-registrations',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'openSessionRegistrations', tags: ['Schedule'], summary: 'Ouvrir les inscriptions d\'une séance', description: 'Exigences : PROG-06, PROP-10. Conflits (409) : stale_object.'),
            security: Access::SESSION_ATTENDEES_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            processor: SessionProcessor::class,
        ),
        new Post(
            uriTemplate: '/sessions/{id}/close-registrations',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'closeSessionRegistrations', tags: ['Schedule'], summary: 'Fermer les inscriptions d\'une séance', description: 'Exigences : PROG-06, PROP-10. Conflits (409) : stale_object.'),
            security: Access::SESSION_ATTENDEES_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            processor: SessionProcessor::class,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class SessionForHost
{
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public string $eventName,
        public string $eventSlug,
        public bool $eventAvailable,
        public string $title,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $timezone,
        public Uuid $locationId,
        public string $locationFullName,
        public SessionAccess $access,
        public bool $registrationsOpen,
        public int $seatsTaken,
        public SessionStatus $status,
        /** Réglage de l'évènement (EVT-05). */
        public bool $canManageAttendees,
        public int $volunteerCount,
        public int $version,
        /** Matériel disponible sur le créneau. */
        public ?string $slotEquipment = null,
        /** Matériel nécessaire de l'activité. */
        public ?string $requiredEquipment = null,
        public ?int $capacity = null,
        public ?string $cancellationReason = null,
    ) {
    }
}
