<?php

declare(strict_types=1);

namespace App\ApiResource\Activity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\MessageInput;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\ActivityUpdateKind;
use App\Entity\Enum\RequestStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Activity\ActivityProcessor;
use App\State\Activity\ActivityProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Demande de mise à jour à valider par un GE : contenu actuel des séances face au contenu
 * proposé, ou co-animateur à valider.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/activity-update-requests',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listActivityUpdateRequests', tags: ['Activity'], summary: 'Modifications d\'activité à valider', description: 'Exigences : PROP-14, EVT-03.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['open', 'accepted', 'declined']])],
        ),
        new Post(
            uriTemplate: '/activity-update-requests/{id}/accept',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'acceptActivityUpdate', tags: ['Activity'], summary: 'Accepter une mise à jour d\'activité (met à jour la copie figée des séances)', description: 'Exigences : PROP-14, NOTIF-09. Conflits (409) : invalid_state.'),
            security: Access::ACTIVITY_UPDATE_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/activity-update-requests/{id}/decline',
            uriVariables: ['id'],
            status: 200,
            input: MessageInput::class,
            openapi: new Operation(operationId: 'declineActivityUpdate', tags: ['Activity'], summary: 'Refuser une mise à jour d\'activité', description: 'Exigences : PROP-14, NOTIF-09. Conflits (409) : invalid_state.'),
            security: Access::ACTIVITY_UPDATE_DECIDE,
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
final readonly class ActivityUpdateRequestForManager
{
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public Uuid $activityId,
        public ActivityUpdateKind $kind,
        public RequestStatus $status,
        public int $sessionCount,
        public string $currentName,
        public ActivityType $currentType,
        public \DateTimeImmutable $createdAt,
        public ?string $currentDescription = null,
        public ?string $currentAudience = null,
        public ?string $proposedName = null,
        public ?string $proposedDescription = null,
        public ?ActivityType $proposedType = null,
        public ?string $proposedAudience = null,
        /** Co-animateur à valider (`host_added`). */
        public ?string $hostDisplayName = null,
    ) {
    }
}
