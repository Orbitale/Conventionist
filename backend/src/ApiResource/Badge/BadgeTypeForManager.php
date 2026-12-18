<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\DuplicateInput;
use App\Entity\Enum\BadgeFormat;
use App\Entity\Enum\BadgeKind;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Badge\BadgePdfProcessor;
use App\State\Badge\BadgeProvider;
use App\State\Badge\BadgeTypeProcessor;
use App\State\Common\SubjectProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Type de badge et son modèle.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/badge-types',
            uriVariables: ['id'],
            provider: BadgeProvider::class,
            openapi: new Operation(operationId: 'listBadgeTypes', tags: ['Badge'], summary: 'Types de badge de l\'évènement', description: 'Exigences : BADGE-01, BADGE-02.'),
            paginationEnabled: false,
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/badge-types',
            uriVariables: ['id'],
            input: BadgeTypeInput::class,
            openapi: new Operation(operationId: 'createBadgeType', tags: ['Badge'], summary: 'Créer un type de badge', description: 'Exigences : BADGE-01, BADGE-04, SEC-07.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/badge-types/{id}',
            uriVariables: ['id'],
            input: UpdateBadgeTypeInput::class,
            openapi: new Operation(operationId: 'updateBadgeType', tags: ['Badge'], summary: 'Modifier un type de badge et son modèle', description: 'Exigences : BADGE-01, BADGE-04. Conflits (409) : stale_object.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/badge-types/{id}/duplicate',
            uriVariables: ['id'],
            status: 201,
            input: DuplicateInput::class,
            openapi: new Operation(operationId: 'duplicateBadgeType', tags: ['Badge'], summary: 'Dupliquer un type de badge (la copie est une liste libre)', description: 'Exigences : BADGE-01.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/badge-types/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteBadgeType', tags: ['Badge'], summary: 'Supprimer un type de badge (sauf les deux types fournis)', description: 'Exigences : BADGE-01. Conflits (409) : provided_type.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/badge-types/{id}/pdf',
            uriVariables: ['id'],
            processor: BadgePdfProcessor::class,
            status: 200,
            outputFormats: ['pdf' => ['application/pdf']],
            output: false,
            input: GenerateBadgesInput::class,
            openapi: new Operation(operationId: 'generateBadgesPdf', tags: ['Badge'], responses: ['200' => new Response(description: 'Fichier', content: new \ArrayObject(['application/pdf' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary']))]))], summary: 'Générer le PDF d\'un type entier ou d\'une sélection', description: 'Exigences : BADGE-05, SEC-16, SEC-12. Conflits (409) : badge_limit, generation_busy.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Post(
            uriTemplate: '/badge-types/{id}/blank-pdf',
            uriVariables: ['id'],
            processor: BadgePdfProcessor::class,
            status: 200,
            outputFormats: ['pdf' => ['application/pdf']],
            output: false,
            input: GenerateBlankBadgesInput::class,
            openapi: new Operation(operationId: 'generateBlankBadgesPdf', tags: ['Badge'], responses: ['200' => new Response(description: 'Fichier', content: new \ArrayObject(['application/pdf' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary']))]))], summary: 'Générer des badges vierges', description: 'Exigences : BADGE-06, SEC-16. Conflits (409) : generation_busy.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: SubjectProvider::class,
    processor: BadgeTypeProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class BadgeTypeForManager
{
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public string $name,
        public string $printedLabel,
        public string $color,
        public BadgeKind $kind,
        public BadgeFormat $format,
        public int $entryCount,
        public int $toRemoveCount,
        public int $toVerifyCount,
        public int $version,
        public ?Uuid $logoId = null,
    ) {
    }
}
