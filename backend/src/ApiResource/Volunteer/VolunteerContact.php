<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Volunteer\VolunteerOrganizationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Coordonnées d'un bénévole (annexe B) : GE, et RE sous les conditions de BENO-09. Chaque
 * consultation par un RE est journalisée ; `X-Offline-Cache: deny`.
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/volunteers/{id}/contact',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getVolunteerContact', tags: ['Volunteer'], summary: 'Coordonnées d\'un bénévole (consultation journalisée)', description: 'Exigences : BENO-09, EVT-15, SEC-12.'),
            security: Access::VOLUNTEER_CONTACT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerContact
{
    public function __construct(
        public Uuid $id,
        public ?string $email = null,
        public ?string $phone = null,
    ) {
    }
}
