<?php

declare(strict_types=1);

namespace App\ApiResource\Activity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Activity\ActivityProcessor;
use App\State\Activity\ActivityProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Animateur d'une activité, vu par ses co-animateurs : nom affiché seulement.
 */
#[ApiResource(
    operations: [
        new Delete(
            uriTemplate: '/activity-hosts/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'removeActivityHost', tags: ['Activity'], summary: 'Retirer un co-animateur (ou se retirer)', description: 'Exigences : PROP-03, SEC-14. Conflits (409) : last_host.'),
            security: Access::ACTIVITY_HOST_REMOVE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ActivityProvider::class,
    processor: ActivityProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class ActivityHostName
{
    public function __construct(
        public Uuid $id,
        public string $displayName,
        public bool $self,
    ) {
    }
}
