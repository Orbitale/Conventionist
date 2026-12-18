<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Volunteer\VolunteerSpaceProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Créneau ouvert au libre-service, vu par un bénévole accepté.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/volunteering/{id}/self-service-shifts',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listSelfServiceShifts', tags: ['Volunteer'], summary: 'Créneaux en libre-service de l\'évènement', description: 'Exigences : BEN-06.'),
            security: Access::VOLUNTEER_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerSpaceProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class SelfServiceShift
{
    public function __construct(
        public Uuid $id,
        public Uuid $postId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        /** « Complet » : maximum atteint. */
        public bool $full,
        /** Le bénévole y est déjà affecté. */
        public bool $assigned,
        public ?string $locationFullName = null,
    ) {
    }
}
