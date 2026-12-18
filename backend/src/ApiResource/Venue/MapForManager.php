<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\DuplicateInput;
use App\ApiResource\Common\MovePositionInput;
use App\ApiResource\Common\VersionInput;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Venue\MapProcessor;
use App\State\Venue\MapProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Plan vu par les gestionnaires du lieu.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/venues/{id}/maps',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVenueMaps', tags: ['Venue'], summary: 'Plans du lieu', description: 'Exigences : PLAN-01.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/venues/{id}/maps',
            uriVariables: ['id'],
            input: CreateMapInput::class,
            openapi: new Operation(operationId: 'createMap', tags: ['Venue'], summary: 'Créer un plan', description: 'Exigences : PLAN-01, PLAN-02, SEC-07.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Get(
            uriTemplate: '/maps/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getMap', tags: ['Venue'], summary: 'Lire un plan', description: 'Exigences : PLAN-03.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/maps/{id}',
            uriVariables: ['id'],
            input: UpdateMapInput::class,
            openapi: new Operation(operationId: 'updateMap', tags: ['Venue'], summary: 'Renommer un plan, changer son image ou son sujet', description: 'Exigences : PLAN-01, PLAN-13. Conflits (409) : stale_object.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/maps/{id}/move',
            uriVariables: ['id'],
            status: 200,
            input: MovePositionInput::class,
            openapi: new Operation(operationId: 'moveMap', tags: ['Venue'], summary: 'Réordonner un plan', description: 'Exigences : PLAN-01. Conflits (409) : stale_object.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/maps/{id}/duplicate',
            uriVariables: ['id'],
            status: 201,
            input: DuplicateInput::class,
            openapi: new Operation(operationId: 'duplicateMap', tags: ['Venue'], summary: 'Dupliquer un plan (image copiée)', description: 'Exigences : PLAN-01, SEC-10. Conflits (409) : quota_exceeded.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/maps/{id}/publish',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'publishMap', tags: ['Venue'], summary: 'Publier un plan', description: 'Exigences : PLAN-11. Conflits (409) : stale_object.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/maps/{id}/unpublish',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'unpublishMap', tags: ['Venue'], summary: 'Dépublier un plan', description: 'Exigences : PLAN-11. Conflits (409) : has_dependents, stale_object.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/maps/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteMap', tags: ['Venue'], summary: 'Supprimer un plan', description: 'Exigences : PLAN-01, PLAN-11. Conflits (409) : has_dependents.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: MapProvider::class,
    processor: MapProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MapForManager
{
    public function __construct(
        public Uuid $id,
        public Uuid $venueId,
        public string $name,
        public Uuid $imageId,
        public int $imageWidth,
        public int $imageHeight,
        public bool $published,
        public int $position,
        public int $elementCount,
        public int $version,
        public ?Uuid $subjectLocationId = null,
    ) {
    }
}
