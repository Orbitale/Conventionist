<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\BadgeEntrySource;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Badge\BadgeEntryProcessor;
use App\State\Badge\BadgeProvider;
use App\State\Common\SubjectProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Entrée de badge persistante.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/badge-types/{id}/entries',
            uriVariables: ['id'],
            provider: BadgeProvider::class,
            openapi: new Operation(operationId: 'listBadgeEntries', tags: ['Badge'], summary: 'Entrées d\'un type de badge', description: 'Exigences : BADGE-02, BADGE-03.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['search' => new QueryParameter(schema: ['type' => 'string']), 'flag' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['to_remove', 'to_verify']])],
        ),
        new Put(
            uriTemplate: '/badge-entries/{id}',
            uriVariables: ['id'],
            input: UpdateBadgeEntryInput::class,
            openapi: new Operation(operationId: 'updateBadgeEntry', tags: ['Badge'], summary: 'Modifier une entrée (lève « à vérifier »)', description: 'Exigences : BADGE-03, BADGE-02. Conflits (409) : stale_object.'),
            security: Access::BADGE_ENTRY_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/badge-entries/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteBadgeEntry', tags: ['Badge'], summary: 'Retirer une entrée', description: 'Exigences : BADGE-03.'),
            security: Access::BADGE_ENTRY_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: SubjectProvider::class,
    processor: BadgeEntryProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class BadgeEntryForManager
{
    public function __construct(
        public Uuid $id,
        public Uuid $badgeTypeId,
        public BadgeEntrySource $source,
        public string $name,
        /** N'est plus éligible (entrée automatique). */
        public bool $toRemove,
        /** Nom changé après acceptation. */
        public bool $toVerify,
        public int $version,
        public ?string $secondaryLine = null,
        public ?\DateTimeImmutable $lastGeneratedAt = null,
    ) {
    }
}
