<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\ActivityType;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Schedule\OrganizationActivityProcessor;
use App\State\Schedule\ScheduleProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Activité de l'organisation, rattachée à l'évènement (PROG-05).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/organization-activities',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listOrganizationActivities', tags: ['Schedule'], summary: 'Activités de l\'organisation de l\'évènement', description: 'Exigences : PROG-05.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/organization-activities/{id}',
            uriVariables: ['id'],
            input: UpdateOrganizationActivityInput::class,
            openapi: new Operation(operationId: 'updateOrganizationActivity', tags: ['Schedule'], summary: 'Modifier une activité de l\'organisation (appliqué à ses séances non terminées)', description: 'Exigences : PROG-05. Conflits (409) : stale_object.'),
            security: Access::ORGANIZATION_ACTIVITY_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/organization-activities/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteOrganizationActivity', tags: ['Schedule'], summary: 'Supprimer une activité de l\'organisation sans séance', description: 'Exigences : PROG-05, RT-03. Conflits (409) : has_dependents.'),
            security: Access::ORGANIZATION_ACTIVITY_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    processor: OrganizationActivityProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class OrganizationActivity
{
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public string $name,
        public ActivityType $type,
        public int $sessionCount,
        public int $version,
        public ?string $description = null,
        public ?string $audience = null,
        public ?string $hostDisplayName = null,
    ) {
    }
}
