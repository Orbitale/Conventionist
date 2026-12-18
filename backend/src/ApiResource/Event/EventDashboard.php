<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\EventStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Event\EventProvider;

/**
 * Compteurs du tableau de bord (EVT-03).
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/events/{id}/dashboard',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getEventDashboard', tags: ['Event'], summary: 'Tableau de bord de l\'évènement', description: 'Exigences : EVT-03.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class EventDashboard
{
    public function __construct(
        public EventStatus $status,
        public bool $schedulePublished,
        public int $emptySlots,
        public int $filledSlots,
        public int $pendingProposals,
        public int $shortlistedProposals,
        public int $seatsTaken,
        /** Somme des jauges des séances planifiées à jauge définie. */
        public int $totalCapacity,
        public int $unlimitedSessions,
        public int $understaffedShifts,
        public float $hoursToFill,
        public int $pendingVolunteers,
        public int $openCancellationRequests,
        public int $openVolunteerRequests,
        public int $pendingActivityUpdates,
        public int $alertCount,
    ) {
    }
}
