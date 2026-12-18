<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\EventStatus;
use App\Security\Http\Strict;
use App\State\Event\EventProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Carte d'un évènement dans « Mes évènements », avec ce qui attend une action.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events',
            openapi: new Operation(operationId: 'listMyEvents', tags: ['Event'], summary: 'Mes évènements (`all=true` : tous, SA seulement)', description: 'Exigences : EVT-01, INST-06.'),
            security: Access::USER,
            parameters: ['scope' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['upcoming', 'draft', 'past', 'archived']]), 'all' => new QueryParameter(schema: ['type' => 'boolean'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class EventSummaryForManager
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public string $slug,
        public EventStatus $status,
        public bool $schedulePublished,
        public bool $finished,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $timezone,
        public string $venueName,
        public int $pendingProposals,
        public int $pendingVolunteers,
        public int $understaffedShifts,
        /** Demandes d'annulation, de bénévoles et de mise à jour d'activité ouvertes. */
        public int $openRequests,
        /** Gestionnaires au compte actif ; seulement en supervision (`all=true`, INST-06) : 0 = objet orphelin. */
        public ?int $activeManagerCount = null,
    ) {
    }
}
