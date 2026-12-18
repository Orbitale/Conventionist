<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\DuplicateInput;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Venue\VenueProcessor;
use App\State\Venue\VenueProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Lieu vu par ses gestionnaires (GL, SA).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/venues',
            openapi: new Operation(operationId: 'listMyVenues', tags: ['Venue'], summary: 'Mes lieux (`all=true` : tous les lieux, SA seulement)', description: 'Exigences : LIEU-01, INST-06.'),
            security: Access::USER,
            parameters: ['all' => new QueryParameter(schema: ['type' => 'boolean'])],
        ),
        new Post(
            uriTemplate: '/venues',
            input: CreateVenueInput::class,
            openapi: new Operation(operationId: 'createVenue', tags: ['Venue'], summary: 'Créer un lieu (l\'auteur en devient gestionnaire)', description: 'Exigences : LIEU-02, ROL-02.'),
            security: Access::VENUE_CREATE,
        ),
        new Get(
            uriTemplate: '/venues/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getVenue', tags: ['Venue'], summary: 'Lire un lieu', description: 'Exigences : LIEU-03.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/venues/{id}',
            uriVariables: ['id'],
            input: UpdateVenueInput::class,
            openapi: new Operation(operationId: 'updateVenue', tags: ['Venue'], summary: 'Modifier les informations d\'un lieu', description: 'Exigences : LIEU-03. Conflits (409) : stale_object.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/venues/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteVenue', tags: ['Venue'], summary: 'Supprimer un lieu', description: 'Exigences : LIEU-09, RT-03. Conflits (409) : has_dependents.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/venues/{id}/duplicate',
            uriVariables: ['id'],
            status: 201,
            input: DuplicateInput::class,
            openapi: new Operation(operationId: 'duplicateVenue', tags: ['Venue'], summary: 'Dupliquer un lieu (agencement et plans, fichiers copiés)', description: 'Exigences : LIEU-08. Conflits (409) : quota_exceeded.'),
            security: Access::VENUE_DUPLICATE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VenueProvider::class,
    processor: VenueProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VenueForManager
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public string $address,
        public int $locationCount,
        /** Nombre d'évènements accueillis, lisibles ou non (LIEU-01). */
        public int $eventCount,
        public int $version,
        public ?string $city = null,
        public ?string $contactDetails = null,
        public ?string $accessInfo = null,
        public ?string $accessibilityInfo = null,
        /** Gestionnaires au compte actif ; seulement en supervision (`all=true`, INST-06) : 0 = objet orphelin. */
        public ?int $activeManagerCount = null,
    ) {
    }
}
