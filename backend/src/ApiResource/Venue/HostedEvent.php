<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Venue\HostedEventProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Évènement accueilli par un lieu, vu par le GL (SEC-21) : nom et dates seulement s'il est
 * publié ou géré par le demandeur.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/venues/{id}/hosted-events',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVenueHostedEvents', tags: ['Venue'], summary: 'Évènements accueillis par le lieu', description: 'Exigences : LIEU-01, SEC-21.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: HostedEventProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class HostedEvent
{
    public function __construct(
        public bool $published,
        /** Vrai si le demandeur est aussi GE de cet évènement. */
        public bool $managed,
        /** Seulement si `managed`. */
        public ?Uuid $eventId = null,
        public ?string $name = null,
        public ?\DateTimeImmutable $startsAt = null,
        public ?\DateTimeImmutable $endsAt = null,
        public ?string $timezone = null,
    ) {
    }
}
