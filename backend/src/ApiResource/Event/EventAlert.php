<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Event\EventProvider;

/**
 * Alerte d'organisation calculée par le serveur (EVT-10).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/alerts',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventAlerts', tags: ['Event'], summary: 'Alertes d\'organisation', description: 'Exigences : EVT-10.'),
            paginationEnabled: false,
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
final readonly class EventAlert
{
    /**
     * @param list<AlertSubject> $subjects
     */
    public function __construct(
        /** `shift_understaffed`, `host_overlap`. */
        public string $code,
        public array $subjects,
    ) {
    }
}
