<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\TimeRange;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use App\State\Volunteer\VolunteerShiftProcessor;

/**
 * Résultat ou aperçu (`dryRun=true`) d'une création en série.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/volunteer-posts/{id}/shifts/batch',
            uriVariables: ['id'],
            status: 200,
            input: VolunteerShiftBatchInput::class,
            openapi: new Operation(operationId: 'createVolunteerShiftBatch', tags: ['Volunteer'], summary: 'Créer des créneaux bénévoles en série sur un poste', description: 'Exigences : BENO-02.'),
            security: Access::VOLUNTEER_POST_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['dryRun' => new QueryParameter(schema: ['type' => 'boolean'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: VolunteerShiftProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerShiftBatch
{
    /**
     * @param list<TimeRange> $created
     */
    public function __construct(
        public bool $applied,
        public array $created,
    ) {
    }
}
