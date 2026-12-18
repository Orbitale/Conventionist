<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Volunteer\VolunteerSpaceProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Poste proposé au public : jamais besoins, effectif ni consignes (BENO-R4).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/public/events/{slug}/volunteer-posts',
            uriVariables: ['slug'],
            openapi: new Operation(operationId: 'listPublicVolunteerPosts', tags: ['Volunteer'], summary: 'Postes proposés au public et leurs créneaux', description: 'Exigences : BEN-01, BENO-R4, SEC-25.'),
            paginationEnabled: false,
            security: Access::PUBLIC,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerSpaceProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class PublicVolunteerPost
{
    /**
     * @param list<PublicShift> $shifts
     */
    public function __construct(
        public Uuid $id,
        public string $name,
        public array $shifts,
        public ?string $publicDescription = null,
        public ?string $teamName = null,
        public ?string $locationFullName = null,
    ) {
    }
}
