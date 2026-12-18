<?php

declare(strict_types=1);

namespace App\ApiResource\Activity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\ActivityType;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Activity\ActivityProcessor;
use App\State\Activity\ActivityProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Activité vue par ses animateurs.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/activities',
            openapi: new Operation(operationId: 'listMyActivities', tags: ['Activity'], summary: 'Mes activités', description: 'Exigences : PROP-01.'),
            security: Access::USER,
        ),
        new Post(
            uriTemplate: '/activities',
            input: ActivityInput::class,
            openapi: new Operation(operationId: 'createActivity', tags: ['Activity'], summary: 'Créer une activité', description: 'Exigences : PROP-02, RT-02. Conflits (409) : activity_limit.'),
            security: Access::USER,
        ),
        new Get(
            uriTemplate: '/activities/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getActivity', tags: ['Activity'], summary: 'Lire une de mes activités', description: 'Exigences : PROP-01, PROP-02.'),
            security: Access::ACTIVITY_HOST,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/activities/{id}',
            uriVariables: ['id'],
            input: UpdateActivityInput::class,
            openapi: new Operation(operationId: 'updateActivity', tags: ['Activity'], summary: 'Modifier une activité (les champs publics des séances placées passent par une demande de mise à jour)', description: 'Exigences : PROP-02, PROP-14. Conflits (409) : stale_object.'),
            security: Access::ACTIVITY_HOST,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/activities/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteActivity', tags: ['Activity'], summary: 'Supprimer une activité sans proposition ni séance', description: 'Exigences : PROP-12, RT-03. Conflits (409) : has_dependents.'),
            security: Access::ACTIVITY_HOST,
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
final readonly class MyActivity
{
    /**
     * @param list<ActivityHostName> $hosts
     */
    public function __construct(
        public Uuid $id,
        public string $name,
        public ActivityType $type,
        public bool $proposable,
        #[ApiProperty(readableLink: true)]
        public array $hosts,
        public int $proposalCount,
        public int $sessionCount,
        /** Demandes de mise à jour en attente de validation (PROP-14). */
        public int $pendingUpdateCount,
        public int $version,
        public ?string $description = null,
        public ?int $usualDurationMinutes = null,
        public ?int $minParticipants = null,
        public ?int $maxParticipants = null,
        public ?string $audience = null,
        public ?string $requiredEquipment = null,
        public ?string $specialNeeds = null,
    ) {
    }
}
