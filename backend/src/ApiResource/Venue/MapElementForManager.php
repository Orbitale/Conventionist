<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\Point;
use App\Entity\Enum\LocationType;
use App\Entity\Enum\MapShape;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Venue\MapElementProcessor;
use App\State\Venue\MapProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Élément d'un plan, avec ce qu'il faut pour la légende (PLAN-09).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/maps/{id}/elements',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listMapElements', tags: ['Venue'], summary: 'Éléments d\'un plan, triés par numéro (non paginé, 500 au plus)', description: 'Exigences : PLAN-03, PLAN-09.'),
            paginationEnabled: false,
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/maps/{id}/elements',
            uriVariables: ['id'],
            input: CreateMapElementInput::class,
            openapi: new Operation(operationId: 'createMapElement', tags: ['Venue'], summary: 'Placer un emplacement sur le plan (plus petit numéro libre)', description: 'Exigences : PLAN-03, PLAN-06, SEC-07. Conflits (409) : element_limit, location_already_placed.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/map-elements/{id}',
            uriVariables: ['id'],
            input: UpdateMapElementInput::class,
            openapi: new Operation(operationId: 'updateMapElement', tags: ['Venue'], summary: 'Déplacer un élément, modifier ses sommets, masquer son libellé', description: 'Exigences : PLAN-04, PLAN-05. Conflits (409) : stale_object.'),
            security: Access::MAP_ELEMENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/map-elements/{id}/number',
            uriVariables: ['id'],
            status: 200,
            input: SetMapElementNumberInput::class,
            openapi: new Operation(operationId: 'setMapElementNumber', tags: ['Venue'], summary: 'Saisir le numéro d\'un élément, avec échange facultatif', description: 'Exigences : PLAN-08, SEC-14. Conflits (409) : number_taken, stale_object.'),
            security: Access::MAP_ELEMENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/map-elements/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'removeMapElement', tags: ['Venue'], summary: 'Retirer un élément du plan', description: 'Exigences : PLAN-04.'),
            security: Access::MAP_ELEMENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: MapProvider::class,
    processor: MapElementProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MapElementForManager
{
    /**
     * @param list<Point> $points
     */
    public function __construct(
        public Uuid $id,
        public Uuid $mapId,
        public Uuid $locationId,
        /** « Étage › Salle › Stand ». */
        public string $locationFullName,
        public LocationType $locationType,
        public MapShape $shape,
        public array $points,
        public int $number,
        public bool $labelHidden,
        public int $version,
    ) {
    }
}
