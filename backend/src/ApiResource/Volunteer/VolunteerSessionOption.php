<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Séance planifiée à laquelle lier un créneau bénévole (« en renfort de… ») : titre, horaire et
 * emplacement seulement. Ni animateurs, ni inscrits, ni jauge.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/volunteer-sessions',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVolunteerSessions', tags: ['Volunteer'], summary: 'Séances planifiées auxquelles lier un créneau bénévole (un responsable ne voit pas les séances masquées)', description: 'Exigences : BENO-03, BENO-R2.'),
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
final readonly class VolunteerSessionOption
{
    public function __construct(
        public Uuid $id,
        public string $title,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $locationFullName,
    ) {
    }
}
