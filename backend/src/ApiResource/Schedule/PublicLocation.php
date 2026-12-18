<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\LocationType;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Emplacement du lieu d'un évènement publié (filtres et programme par emplacement).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/public/events/{slug}/locations',
            uriVariables: ['slug'],
            openapi: new Operation(operationId: 'listPublicEventLocations', tags: ['Schedule'], summary: 'Emplacements du lieu d\'un évènement publié', description: 'Exigences : PUB-04, PUB-05.'),
            paginationEnabled: false,
            security: Access::PUBLIC,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class PublicLocation
{
    public function __construct(
        public Uuid $id,
        public LocationType $type,
        public string $name,
        public string $fullName,
        public int $position,
        public ?Uuid $parentId = null,
        public ?string $accessibilityNotes = null,
    ) {
    }
}
