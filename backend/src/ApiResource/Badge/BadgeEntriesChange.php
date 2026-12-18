<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Badge\BadgeEntryProcessor;
use App\State\Common\SubjectProvider;

/**
 * Bilan d'une opération sur la liste d'un type.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/badge-types/{id}/refresh',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'refreshBadgeEntries', tags: ['Badge'], summary: 'Recalculer les entrées automatiques (à l\'ouverture de la liste et avant génération)', description: 'Exigences : BADGE-02.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/badge-types/{id}/entries/add',
            uriVariables: ['id'],
            status: 200,
            input: AddBadgeEntriesInput::class,
            openapi: new Operation(operationId: 'addBadgeEntries', tags: ['Badge'], summary: 'Ajouter une ou plusieurs lignes à une liste libre', description: 'Exigences : BADGE-03. Conflits (409) : provided_type.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/badge-types/{id}/entries/from-source',
            uriVariables: ['id'],
            status: 200,
            input: AddBadgeEntriesFromSourceInput::class,
            openapi: new Operation(operationId: 'addBadgeEntriesFromSource', tags: ['Badge'], summary: 'Ajouter depuis les bénévoles, animateurs ou gestionnaires filtrés', description: 'Exigences : BADGE-03. Conflits (409) : provided_type.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/badge-types/{id}/entries/deduplicate',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'deduplicateBadgeEntries', tags: ['Badge'], summary: 'Dédoublonner une liste libre', description: 'Exigences : BADGE-03.'),
            security: Access::BADGE_TYPE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/badge-types/{id}/entries/import',
            uriVariables: ['id'],
            status: 200,
            inputFormats: ['multipart' => ['multipart/form-data']],
            input: false,
            deserialize: false,
            openapi: new Operation(operationId: 'importBadgeEntries', tags: ['Badge'], summary: 'Importer un CSV (1 Mo, 2 000 lignes, UTF-8, 2 colonnes)', description: 'Exigences : BADGE-03, SEC-16. Conflits (409) : provided_type.', requestBody: new RequestBody(description: 'Fichier dans le champ « file »', content: new \ArrayObject(['multipart/form-data' => new MediaType(schema: new \ArrayObject(['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]))]), required: true)),
            security: Access::BADGE_TYPE_MANAGE,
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
final readonly class BadgeEntriesChange
{
    public function __construct(
        public int $added,
        public int $removed,
        /** Entrées marquées « à retirer » ou « à vérifier » par le recalcul. */
        public int $flagged,
    ) {
    }
}
