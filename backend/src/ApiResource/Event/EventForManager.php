<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\ConfirmVersionInput;
use App\ApiResource\Common\VersionInput;
use App\Entity\Enum\EventStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Event\EventProcessor;
use App\State\Event\EventProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Évènement vu par ses gestionnaires.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/events',
            input: CreateEventInput::class,
            openapi: new Operation(operationId: 'createEvent', tags: ['Event'], summary: 'Créer un évènement en brouillon (l\'auteur en devient gestionnaire)', description: 'Exigences : EVT-02, ROL-02, ROL-03, RT-01.'),
            security: Access::EVENT_CREATE,
        ),
        new Get(
            uriTemplate: '/events/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getEvent', tags: ['Event'], summary: 'Lire un évènement', description: 'Exigences : EVT-04, EVT-05, EVT-11.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/events/{id}',
            uriVariables: ['id'],
            input: UpdateEventInput::class,
            openapi: new Operation(operationId: 'updateEvent', tags: ['Event'], summary: 'Modifier les informations d\'un évènement', description: 'Exigences : EVT-04, RT-02, SEC-07. Conflits (409) : slug_taken, stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/events/{id}/settings',
            uriVariables: ['id'],
            input: UpdateEventSettingsInput::class,
            openapi: new Operation(operationId: 'updateEventSettings', tags: ['Event'], summary: 'Modifier les ouvertures et réglages', description: 'Exigences : EVT-05. Conflits (409) : stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/change-venue',
            uriVariables: ['id'],
            status: 200,
            input: ChangeEventVenueInput::class,
            openapi: new Operation(operationId: 'changeEventVenue', tags: ['Event'], summary: 'Changer le lieu d\'un évènement', description: 'Exigences : EVT-09, ROL-03. Conflits (409) : has_dependents, stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/publish',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'publishEvent', tags: ['Event'], summary: 'Publier l\'évènement', description: 'Exigences : EVT-06, SEC-25. Conflits (409) : slug_taken, checklist_incomplete, stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/unpublish',
            uriVariables: ['id'],
            status: 200,
            input: ConfirmVersionInput::class,
            openapi: new Operation(operationId: 'unpublishEvent', tags: ['Event'], summary: 'Dépublier l\'évènement (confirmation s\'il a des inscriptions ou candidatures)', description: 'Exigences : EVT-06. Conflits (409) : confirmation_required, stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/publish-schedule',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'publishEventSchedule', tags: ['Event'], summary: 'Publier le programme', description: 'Exigences : EVT-14. Conflits (409) : checklist_incomplete, stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/unpublish-schedule',
            uriVariables: ['id'],
            status: 200,
            input: ConfirmVersionInput::class,
            openapi: new Operation(operationId: 'unpublishEventSchedule', tags: ['Event'], summary: 'Dépublier le programme (confirmation s\'il existe des inscriptions)', description: 'Exigences : EVT-14. Conflits (409) : confirmation_required, stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/archive',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'archiveEvent', tags: ['Event'], summary: 'Archiver l\'évènement', description: 'Exigences : EVT-11. Conflits (409) : stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/unarchive',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'unarchiveEvent', tags: ['Event'], summary: 'Désarchiver l\'évènement', description: 'Exigences : EVT-11. Conflits (409) : stale_object.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/anonymize',
            uriVariables: ['id'],
            status: 200,
            input: ConfirmVersionInput::class,
            openapi: new Operation(operationId: 'anonymizeEvent', tags: ['Event'], summary: 'Anonymiser inscriptions et candidatures d\'un évènement terminé', description: 'Exigences : EVT-13, SEC-24. Conflits (409) : event_not_finished, confirmation_required.'),
            security: Access::EVENT_ANONYMIZE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/events/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteEvent', tags: ['Event'], summary: 'Supprimer un évènement en brouillon sans inscription, candidature ni proposition', description: 'Exigences : EVT-11, RT-03. Conflits (409) : has_dependents.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    processor: EventProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class EventForManager
{
    public function __construct(
        public Uuid $id,
        public Uuid $venueId,
        public string $venueName,
        public string $name,
        public string $slug,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $timezone,
        public EventStatus $status,
        public bool $schedulePublished,
        public bool $finished,
        public bool $proposalsOpen,
        public bool $registrationsOpen,
        public bool $volunteerApplicationsOpen,
        public bool $hostsManageRegistrations,
        public bool $accountRequiredForRegistration,
        public int $version,
        public ?string $description = null,
        public ?string $ticketingUrl = null,
        public ?Uuid $coverId = null,
        public ?string $contactEmail = null,
        public ?\DateTimeImmutable $proposalsDeadline = null,
        public ?\DateTimeImmutable $registrationsOpenAt = null,
        public ?\DateTimeImmutable $volunteerApplicationsDeadline = null,
        public ?int $maxConcurrentSeats = null,
        public ?\DateTimeImmutable $anonymizedAt = null,
    ) {
    }
}
