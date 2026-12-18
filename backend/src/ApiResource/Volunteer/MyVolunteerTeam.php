<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\EventStatus;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Équipe dont le compte est responsable, avec son évènement : c'est par là qu'un responsable
 * retrouve ses évènements (`listMyEvents` est réservée aux gestionnaires). Aucune donnée
 * personnelle ; les compteurs ne portent que sur l'équipe.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/volunteer-teams',
            openapi: new Operation(operationId: 'listMyVolunteerTeams', tags: ['Volunteer'], summary: 'Équipes bénévoles dont je suis responsable', description: 'Exigences : CPT-07, BENO-02, BENO-06.'),
            security: Access::USER,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class MyVolunteerTeam
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public string $color,
        public Uuid $eventId,
        public string $eventName,
        public EventStatus $eventStatus,
        public bool $finished,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $timezone,
        /** Créneaux non terminés de l'équipe en manque (BENO-04). */
        public int $understaffedShifts,
        /** Souhaits à traiter de bénévoles acceptés, sur les postes de l'équipe (BENO-06). */
        public int $pendingWishes,
    ) {
    }
}
