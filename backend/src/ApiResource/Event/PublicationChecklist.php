<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Event\EventProvider;

/**
 * Listes de contrôle avant publication (évènement et programme) et ce qu'une dépublication
 * affecterait.
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/events/{id}/publication-checklist',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getEventPublicationChecklist', tags: ['Event'], summary: 'Listes de contrôle de publication', description: 'Exigences : EVT-06, EVT-14.'),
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
final readonly class PublicationChecklist
{
    /**
     * @param list<ChecklistItem> $eventItems
     * @param list<ChecklistItem> $scheduleItems
     */
    public function __construct(
        public array $eventItems,
        public array $scheduleItems,
        public int $registrationCount,
        public int $volunteerCount,
    ) {
    }
}
