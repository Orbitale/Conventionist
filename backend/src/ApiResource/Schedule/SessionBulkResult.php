<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;
use App\State\Schedule\SessionProcessor;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/events/{id}/sessions/open-registrations',
            uriVariables: ['id'],
            status: 200,
            input: SessionSelectionInput::class,
            openapi: new Operation(operationId: 'openRegistrationsForSessions', tags: ['Schedule'], summary: 'Ouvrir les inscriptions d\'une sélection de séances', description: 'Exigences : PROG-06.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    processor: SessionProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class SessionBulkResult
{
    public function __construct(
        public int $updated,
    ) {
    }
}
