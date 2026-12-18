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
use App\ApiResource\Common\VersionInput;
use App\Entity\Enum\LocationType;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Venue\LocationProcessor;
use App\State\Venue\LocationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Emplacement de l'arbre d'un lieu. Mêmes champs pour le GL et pour la lecture bornée
 * (SEC-21).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/venues/{id}/locations',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVenueLocations', tags: ['Venue'], summary: 'Arbre des emplacements du lieu (liste à plat ordonnée, non paginée)', description: 'Exigences : LIEU-04, LIEU-05, SEC-21, HL-05.'),
            paginationEnabled: false,
            security: Access::VENUE_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/venues/{id}/locations',
            uriVariables: ['id'],
            input: CreateLocationInput::class,
            openapi: new Operation(operationId: 'createLocation', tags: ['Venue'], summary: 'Ajouter un étage, une salle ou un stand', description: 'Exigences : LIEU-04.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/locations/{id}',
            uriVariables: ['id'],
            input: UpdateLocationInput::class,
            openapi: new Operation(operationId: 'updateLocation', tags: ['Venue'], summary: 'Renommer un emplacement et modifier ses réglages', description: 'Exigences : LIEU-04, LIEU-05, PLAN-13. Conflits (409) : stale_object.'),
            security: Access::LOCATION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/locations/{id}/move',
            uriVariables: ['id'],
            status: 200,
            input: MoveLocationInput::class,
            openapi: new Operation(operationId: 'moveLocation', tags: ['Venue'], summary: 'Réordonner ou déplacer un emplacement', description: 'Exigences : LIEU-04, PROG-R2. Conflits (409) : slot_overlap, stale_object.'),
            security: Access::LOCATION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/locations/{id}/deactivate',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'deactivateLocation', tags: ['Venue'], summary: 'Désactiver un emplacement', description: 'Exigences : LIEU-10. Conflits (409) : stale_object.'),
            security: Access::LOCATION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/locations/{id}/activate',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'activateLocation', tags: ['Venue'], summary: 'Réactiver un emplacement', description: 'Exigences : LIEU-10. Conflits (409) : stale_object.'),
            security: Access::LOCATION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/locations/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteLocation', tags: ['Venue'], summary: 'Supprimer un emplacement inutilisé et ses enfants inutilisés', description: 'Exigences : LIEU-06, RT-03, PLAN-13. Conflits (409) : has_dependents.'),
            security: Access::LOCATION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: LocationProvider::class,
    processor: LocationProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class LocationNode
{
    /**
     * @param list<EquipmentItem> $equipment
     */
    public function __construct(
        public Uuid $id,
        public LocationType $type,
        public string $name,
        public int $position,
        public bool $active,
        public array $equipment,
        public int $version,
        public ?Uuid $parentId = null,
        public ?int $capacity = null,
        public ?string $accessibilityNotes = null,
    ) {
    }
}
