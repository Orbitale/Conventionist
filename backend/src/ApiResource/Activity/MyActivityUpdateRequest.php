<?php

declare(strict_types=1);

namespace App\ApiResource\Activity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\ActivityUpdateKind;
use App\Entity\Enum\RequestStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Activity\ActivityProvider;
use App\State\NotImplemented\NotImplementedProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Suivi, par l'animateur, d'une demande de mise à jour (PROP-14).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/activities/{id}/update-requests',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listMyActivityUpdateRequests', tags: ['Activity'], summary: 'Demandes de mise à jour d\'une de mes activités', description: 'Exigences : PROP-14.'),
            security: Access::ACTIVITY_HOST,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ActivityProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MyActivityUpdateRequest
{
    public function __construct(
        public Uuid $id,
        public Uuid $activityId,
        public Uuid $eventId,
        public string $eventName,
        public ActivityUpdateKind $kind,
        public RequestStatus $status,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $decidedAt = null,
    ) {
    }
}
