<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\LocationType;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Emplacement où situer un poste bénévole : de quoi choisir, rien d'autre de l'agencement (ni
 * capacité, ni matériel, ni notes).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/volunteer-locations',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVolunteerLocations', tags: ['Volunteer'], summary: 'Emplacements où situer un poste bénévole (non paginé)', description: 'Exigences : BENO-01, BENO-R1.'),
            paginationEnabled: false,
            security: Access::EVENT_VOLUNTEERS_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerLocationOption
{
    public function __construct(
        public Uuid $id,
        public LocationType $type,
        public string $fullName,
    ) {
    }
}
