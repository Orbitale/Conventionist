<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Strict;
use App\State\Event\EventProvider;
use Symfony\Component\Uid\Uuid;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/public/events',
            openapi: new Operation(operationId: 'listPublicEvents', tags: ['Event'], summary: 'Évènements publiés, à venir ou terminés', description: 'Exigences : PUB-01.'),
            security: Access::PUBLIC,
            parameters: ['period' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['upcoming', 'past']])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class PublicEventSummary
{
    public function __construct(
        public Uuid $id,
        public string $slug,
        public string $name,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $timezone,
        public bool $finished,
        public string $venueName,
        /** Ouvertures effectives : réglage, date limite et fin de l'évènement pris en compte (EVT-05). */
        public bool $proposalsOpen,
        public bool $volunteerApplicationsOpen,
        /** Début de la description, en texte brut. */
        public ?string $summary = null,
        public ?string $venueCity = null,
        public ?Uuid $coverId = null,
    ) {
    }
}
