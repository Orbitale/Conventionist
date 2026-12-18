<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Proposal\ProposalProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Emplacement qu'un animateur peut souhaiter dans une suggestion, y compris avant la publication du
 * programme : identifiant et nom complet, rien d'autre.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/proposable-locations',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listProposableLocations', tags: ['Proposal'], summary: 'Emplacements qu\'une proposition peut souhaiter', description: 'Exigences : PROP-04, SEC-25.'),
            paginationEnabled: false,
            security: Access::EVENT_PROPOSE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ProposalProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class ProposableLocation
{
    public function __construct(
        public Uuid $id,
        public string $fullName,
    ) {
    }
}
