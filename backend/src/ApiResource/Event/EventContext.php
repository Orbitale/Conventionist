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
use Symfony\Component\Uid\Uuid;

/**
 * Ce qu'un compte lié à un évènement en lit quel que soit son état (EVT-11, SEC-25) : nom,
 * dates et ses propres rôles. Sert au sélecteur d'évènement et aux menus (CPT-09).
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/events/{id}/context',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getEventContext', tags: ['Event'], summary: 'Nom, dates et rôles du compte sur un évènement', description: 'Exigences : CPT-07, CPT-09, EVT-11, SEC-25.'),
            security: Access::EVENT_ACCESS,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class EventContext
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public Uuid $id,
        public string $name,
        public string $slug,
        public string $timezone,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public EventStatus $status,
        public bool $schedulePublished,
        /** Faux si l'évènement est dépublié ou archivé (« évènement indisponible », CPT-07). */
        public bool $available,
        /** Parmi `manager`, `team_lead`, `host`, `volunteer`, `attendee`. */
        public array $roles,
    ) {
    }
}
