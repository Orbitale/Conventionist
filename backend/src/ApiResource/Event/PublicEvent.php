<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Event\EventProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Page publique d'un évènement publié (PUB-02).
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/public/events/{slug}',
            uriVariables: ['slug'],
            openapi: new Operation(operationId: 'getPublicEvent', tags: ['Event'], summary: 'Page publique d\'un évènement publié', description: 'Exigences : PUB-02, EVT-14, SEC-25, HL-05.'),
            security: Access::PUBLIC,
        ),
        new Get(
            uriTemplate: '/events/{id}/preview',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getEventPreview', tags: ['Event'], summary: 'Aperçu de la page publique, réservé aux gestionnaires', description: 'Exigences : EVT-06.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class PublicEvent
{
    /**
     * @param list<string> $days
     */
    public function __construct(
        public Uuid $id,
        public string $slug,
        public string $name,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $timezone,
        public bool $finished,
        /** Jours de l'évènement (`AAAA-MM-JJ`, fuseau de l'évènement), pour la chronologie. */
        public array $days,
        public string $venueName,
        public string $venueAddress,
        public bool $schedulePublished,
        /** Ouverture effective (réglage, date limite, évènement non terminé). */
        public bool $proposalsOpen,
        public bool $registrationsOpen,
        public bool $volunteerApplicationsOpen,
        public bool $accountRequiredForRegistration,
        public ?string $description = null,
        public ?string $venueCity = null,
        public ?string $venueAccessInfo = null,
        public ?string $venueAccessibilityInfo = null,
        /** E-mail de contact public de l'évènement (EVT-04) — pas une donnée de compte. */
        public ?string $contactEmail = null,
        public ?string $ticketingUrl = null,
        public ?Uuid $coverId = null,
    ) {
    }
}
