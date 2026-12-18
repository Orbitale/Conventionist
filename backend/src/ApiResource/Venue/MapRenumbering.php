<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\VersionInput;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Venue\MapElementProcessor;
use App\State\Venue\MapProvider;

/**
 * Résultat ou aperçu (`dryRun=true`, qui n'écrit rien) d'une renumérotation.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/maps/{id}/renumber',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'renumberMap', tags: ['Venue'], summary: 'Renuméroter les éléments de 1 à N', description: 'Exigences : PLAN-07, SEC-14. Conflits (409) : stale_object.'),
            security: Access::MAP_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['dryRun' => new QueryParameter(schema: ['type' => 'boolean'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: MapProvider::class,
    processor: MapElementProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MapRenumbering
{
    /**
     * @param list<MapNumberChange> $changes
     */
    public function __construct(
        public bool $applied,
        /** Éléments dont le numéro change, « ancien → nouveau ». */
        public array $changes,
    ) {
    }
}
