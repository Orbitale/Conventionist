<?php

declare(strict_types=1);

namespace App\State\Event;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Invitation\InvitationManager;
use App\ApiResource\Common\ConfirmVersionInput;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Event\ChangeEventVenueInput;
use App\ApiResource\Event\CreateEventInput;
use App\ApiResource\Event\EventForManager;
use App\ApiResource\Event\UpdateEventInput;
use App\ApiResource\Event\UpdateEventSettingsInput;
use App\Domain\Event\Audit\EventAudit;
use App\Domain\Event\EventAnonymizer;
use App\Domain\Event\EventLifecycle;
use App\Domain\Event\PublicationChecklistRule;
use App\Domain\Event\Slug;
use App\Domain\File\StoredFiles;
use App\Entity\Activity;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\EventMap;
use App\Entity\Proposal;
use App\Entity\Registration;
use App\Entity\StoredFile;
use App\Entity\TimeSlot;
use App\Entity\Venue;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Schedule\GuestHostInvitationType;
use App\State\Schedule\SessionPlacement;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Écritures sur un évènement (ressource `EventForManager`) : création, informations, réglages,
 * lieu, publications, archivage, anonymisation, suppression. Le droit est vérifié avant (voter,
 * provider) ; les règles d'état répondent 409 avec un code stable (API-CONTRACT §5).
 *
 * @implements ProcessorInterface<mixed, EventForManager|null>
 */
final readonly class EventProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private EventView $view,
        private EventStats $stats,
        private EventAccess $access,
        private CurrentSession $session,
        private EventAudit $audit,
        private ClockInterface $clock,
        private InvitationManager $invitations,
        private StoredFiles $files,
        private SessionPlacement $placement,
        private EventAnonymizer $anonymizer,
        #[Autowire(service: 'html_sanitizer.sanitizer.app.rich_text_sanitizer')]
        private HtmlSanitizerInterface $sanitizer,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?EventForManager
    {
        $id = Api::operationId($operation);
        if ('createEvent' === $id) {
            \assert($data instanceof CreateEventInput);

            return $this->create($data);
        }

        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();

        if ('deleteEvent' === $id) {
            $removed = Api::transaction($this->em, function () use ($uuid): array {
                $event = $this->em->find(Event::class, $uuid) ?? throw Api::notFound();
                $this->placement->lock($event);

                return $this->delete($event);
            });
            // Le contenu des fichiers n'est effacé qu'une fois la suppression validée.
            array_map($this->files->deleteContents(...), $removed);

            return null;
        }

        $obsolete = null;
        $view = Api::transaction($this->em, function () use ($id, $uuid, $data, &$obsolete): EventForManager {
            $event = $this->em->find(Event::class, $uuid) ?? throw Api::notFound();
            // Verrou puis relecture : la décision porte sur l'état courant, et rien ne se crée au
            // programme pendant un changement de lieu, une publication ou un archivage (SEC-14).
            $this->placement->lock($event, archivedToo: \in_array($id, ['unarchiveEvent', 'anonymizeEvent'], true));

            if ($data instanceof VersionInput || $data instanceof ConfirmVersionInput || $data instanceof UpdateEventInput || $data instanceof UpdateEventSettingsInput || $data instanceof ChangeEventVenueInput) {
                Api::checkVersion($event->version, $data->version);
            }

            try {
                match (true) {
                    $data instanceof UpdateEventInput => $obsolete = $this->update($event, $data),
                    $data instanceof UpdateEventSettingsInput => $this->settings($event, $data),
                    $data instanceof ChangeEventVenueInput => $this->changeVenue($event, $data),
                    'publishEvent' === $id => $this->publish($event),
                    'unpublishEvent' === $id && $data instanceof ConfirmVersionInput => $this->unpublish($event, $data->confirm),
                    'publishEventSchedule' === $id => $this->publishSchedule($event),
                    'unpublishEventSchedule' === $id && $data instanceof ConfirmVersionInput => $this->unpublishSchedule($event, $data->confirm),
                    'archiveEvent' === $id => $this->archive($event),
                    'unarchiveEvent' === $id => $this->unarchive($event),
                    'anonymizeEvent' === $id && $data instanceof ConfirmVersionInput => $this->anonymize($event, $data->confirm),
                    default => throw new \LogicException(\sprintf('Opération non prise en charge : %s.', $id)),
                };
                $this->em->flush();
            } catch (UniqueConstraintViolationException) {
                // Deux publications simultanées à la même adresse : l'index unique partiel tranche.
                throw self::slugTaken();
            }

            return $this->view->forManager($event);
        });
        if (null !== $obsolete) {
            $this->files->deleteContents($obsolete);
        }

        return $view;
    }

    private function create(CreateEventInput $input): EventForManager
    {
        $user = $this->session->requireUser();
        if ($input->endsAt <= $input->startsAt) {
            Violations::fail(['endsAt' => 'range.invalid']);
        }
        $venue = $this->em->find(Venue::class, $input->venueId);
        if (null === $venue || !$this->access->canOrganizeAt($venue, $user)) {
            throw Api::notFound();
        }

        return Api::transaction($this->em, function () use ($input, $venue, $user): EventForManager {
            $now = $this->clock->now();
            $event = new Event($venue, Api::name($input->name), Slug::fromName($input->name), $input->startsAt, $input->endsAt, $input->timezone, $now);
            $event->description = $this->richText($input->description);
            $event->proposalsOpen = $input->proposalsOpen;
            $event->registrationsOpen = $input->registrationsOpen;
            $event->volunteerApplicationsOpen = $input->volunteerApplicationsOpen;
            $this->em->persist($event);
            $this->em->persist(new EventManager($event, $user, $now));
            $this->em->flush();
            $this->audit->log('event.event.created', $event, data: ['name' => $event->name], actor: $user);

            return $this->view->forManager($event);
        });
    }

    /**
     * @return string|null contenu de l'ancienne couverture, à effacer une fois la modification validée
     */
    private function update(Event $event, UpdateEventInput $input): ?string
    {
        // Tous les refus d'abord : une entité modifiée puis refusée resterait sale dans l'unité de travail.
        $name = Api::name($input->name);
        $previousCover = $event->cover;
        $cover = null;
        if (null !== $input->coverId) {
            // SEC-07 : l'image doit être une couverture envoyée pour CET évènement.
            $cover = $this->em->find(StoredFile::class, $input->coverId);
            if (null === $cover || StoredFilePurpose::EventCover !== $cover->purpose || null === $cover->event || !$cover->event->id->equals($event->id)) {
                Violations::fail(['coverId' => 'file.unknown']);
            }
        }
        // EVT-04, SEC-25 : l'adresse publique n'est réservée que pour un évènement publié.
        if ($input->slug !== $event->slug && EventLifecycle::isPublic($event->status) && !$this->view->slugAvailable($event, $input->slug)) {
            throw self::slugTaken();
        }

        $event->name = $name;
        $event->slug = $input->slug;
        $event->description = $this->richText($input->description);
        $event->ticketingUrl = self::blankToNull($input->ticketingUrl);
        $event->contactEmail = self::blankToNull($input->contactEmail);
        $event->cover = $cover;

        // Une couverture remplacée ne sert plus à rien : elle ne pèse plus sur le quota.
        return null === $previousCover || $previousCover === $event->cover ? null : $this->files->removeIfUnreferenced($previousCover, [$event]);
    }

    private function settings(Event $event, UpdateEventSettingsInput $input): void
    {
        $event->proposalsOpen = $input->proposalsOpen;
        $event->registrationsOpen = $input->registrationsOpen;
        $event->volunteerApplicationsOpen = $input->volunteerApplicationsOpen;
        $event->hostsManageRegistrations = $input->hostsManageRegistrations;
        $event->accountRequiredForRegistration = $input->accountRequiredForRegistration;
        $event->proposalsDeadline = $input->proposalsDeadline;
        $event->registrationsOpenAt = $input->registrationsOpenAt;
        $event->volunteerApplicationsDeadline = $input->volunteerApplicationsDeadline;
        $event->maxConcurrentSeats = $input->maxConcurrentSeats;
    }

    /**
     * EVT-09 : refusé tant qu'existent des créneaux, des postes localisés ou des plans affichés ;
     * l'auteur satisfait ROL-03 sur le lieu cible (sinon 404, déjà vérifié par le provider).
     */
    private function changeVenue(Event $event, ChangeEventVenueInput $input): void
    {
        $venue = $this->em->find(Venue::class, $input->venueId);
        if (null === $venue || !$this->access->canOrganizeAt($venue, $this->session->requireUser())) {
            throw Api::notFound();
        }
        $blockers = [];
        foreach ([
            'time_slots' => [TimeSlot::class, $this->em->createQuery(\sprintf('SELECT COUNT(o.id) FROM %s o WHERE o.event = :event', TimeSlot::class))],
            'located_posts' => [VolunteerPost::class, $this->em->createQuery(\sprintf('SELECT COUNT(o.id) FROM %s o WHERE o.event = :event AND o.location IS NOT NULL', VolunteerPost::class))],
            'displayed_maps' => [EventMap::class, $this->em->createQuery(\sprintf('SELECT COUNT(o.id) FROM %s o WHERE o.event = :event', EventMap::class))],
        ] as $code => [$class, $query]) {
            $count = (int) $query->setParameter('event', $event)->getSingleScalarResult();
            if ($count > 0) {
                $blockers[] = self::blocker($code, $class, $count);
            }
        }
        if ([] !== $blockers) {
            throw ApiProblemException::conflict('has_dependents', 'Le lieu ne peut pas changer tant que le programme y est attaché.', ['blockers' => $blockers, 'hiddenCount' => 0]);
        }
        if (!$venue->id->equals($event->venue->id)) {
            $from = $event->venue;
            $event->venue = $venue;
            $this->audit->log('event.event.venue_changed', $event, data: ['from' => $from->id->toRfc4122(), 'to' => $venue->id->toRfc4122()]);
        }
    }

    private function publish(Event $event): void
    {
        if (!EventLifecycle::canPublish($event->status)) {
            throw self::invalidState();
        }
        $items = $this->view->eventItems($event);
        $missing = array_keys(array_filter($items, static fn (bool $ok): bool => !$ok));
        if ([PublicationChecklistRule::SLUG_AVAILABLE] === $missing) {
            throw self::slugTaken();
        }
        if ([] !== $missing) {
            throw ApiProblemException::conflict('checklist_incomplete', 'La liste de contrôle de publication est incomplète.', ['missing' => $missing]);
        }
        $event->status = EventStatus::Published;
        $this->audit->log('event.event.published', $event);
    }

    /**
     * EVT-06 : dépublier un évènement ayant des inscriptions ou des candidatures demande
     * confirmation ; elles sont conservées.
     */
    private function unpublish(Event $event, bool $confirm): void
    {
        if (!EventLifecycle::canUnpublish($event->status)) {
            throw self::invalidState();
        }
        $registrations = $this->stats->activeRegistrations($event);
        $volunteers = $this->stats->activeVolunteers($event);
        if (!$confirm && $registrations + $volunteers > 0) {
            throw ApiProblemException::conflict('confirmation_required', 'Des inscriptions ou des candidatures existent : confirmez la dépublication.', ['registrationCount' => $registrations, 'volunteerCount' => $volunteers]);
        }
        $event->status = EventStatus::Draft;
        $this->audit->log('event.event.unpublished', $event, data: ['registrationCount' => $registrations, 'volunteerCount' => $volunteers]);
    }

    private function publishSchedule(Event $event): void
    {
        if ($event->schedulePublished) {
            throw self::invalidState();
        }
        $items = $this->view->scheduleItems($event);
        if (!PublicationChecklistRule::isComplete($items)) {
            throw ApiProblemException::conflict('checklist_incomplete', 'Le programme ne contient aucune séance visible.', ['missing' => array_keys(array_filter($items, static fn (bool $ok): bool => !$ok))]);
        }
        $event->schedulePublished = true;
        $this->audit->log('event.schedule.published', $event);
    }

    private function unpublishSchedule(Event $event, bool $confirm): void
    {
        if (!$event->schedulePublished) {
            throw self::invalidState();
        }
        $registrations = $this->stats->activeRegistrations($event);
        if (!$confirm && $registrations > 0) {
            throw ApiProblemException::conflict('confirmation_required', 'Des inscriptions existent : confirmez la dépublication du programme.', ['registrationCount' => $registrations]);
        }
        $event->schedulePublished = false;
        $this->audit->log('event.schedule.unpublished', $event, data: ['registrationCount' => $registrations]);
    }

    private function archive(Event $event): void
    {
        if (!EventLifecycle::canArchive($event->status)) {
            throw self::invalidState();
        }
        $this->audit->log('event.event.archived', $event, data: ['from' => $event->status->value]);
        $event->status = EventStatus::Archived;
    }

    private function unarchive(Event $event): void
    {
        if (!EventLifecycle::canUnarchive($event->status)) {
            throw self::invalidState();
        }
        $event->status = EventLifecycle::afterUnarchive();
        $this->audit->log('event.event.unarchived', $event);
    }

    /**
     * EVT-13 : après la fin de l'évènement, noms, e-mails, téléphones, accompagnants, messages,
     * disponibilités et notes des inscriptions et candidatures sont remplacés ; les compteurs
     * (effectifs, états, affectations) sont conservés. Sans retour.
     */
    private function anonymize(Event $event, bool $confirm): void
    {
        $now = $this->clock->now();
        if (!EventLifecycle::isFinished($event->endsAt, $now)) {
            throw ApiProblemException::conflict('event_not_finished', 'L\'évènement n\'est pas terminé.');
        }
        if (!$confirm) {
            throw ApiProblemException::conflict('confirmation_required', 'L\'anonymisation est définitive : confirmez-la.', ['registrationCount' => $this->stats->activeRegistrations($event), 'volunteerCount' => $this->stats->activeVolunteers($event)]);
        }
        $counts = $this->anonymizer->anonymize($event, $now);
        $this->audit->log('event.event.anonymized', $event, data: $counts);
    }

    /**
     * EVT-11, RT-03 : suppression en brouillon seulement, sans inscription, candidature ni
     * proposition, **quel que soit leur état** (une proposition retirée reste l'objet de son auteur).
     *
     * @return list<string> noms de stockage des fichiers de l'évènement, à effacer après validation
     */
    private function delete(Event $event): array
    {
        $blockers = [];
        if (!EventLifecycle::canDelete($event->status)) {
            $blockers[] = self::blocker('not_draft', Event::class, 1);
        }
        foreach ([
            'registrations' => [Registration::class, $this->em->createQuery(\sprintf('SELECT COUNT(o.id) FROM %s o JOIN o.session s WHERE s.event = :event', Registration::class))],
            'volunteers' => [Volunteer::class, $this->em->createQuery(\sprintf('SELECT COUNT(o.id) FROM %s o WHERE o.event = :event', Volunteer::class))],
            'proposals' => [Proposal::class, $this->em->createQuery(\sprintf('SELECT COUNT(o.id) FROM %s o WHERE o.event = :event', Proposal::class))],
        ] as $code => [$class, $query]) {
            $count = (int) $query->setParameter('event', $event)->getSingleScalarResult();
            if ($count > 0) {
                $blockers[] = self::blocker($code, $class, $count);
            }
        }
        if ([] !== $blockers) {
            throw ApiProblemException::conflict('has_dependents', 'L\'évènement ne peut pas être supprimé : archivez-le.', ['blockers' => $blockers, 'hiddenCount' => 0]);
        }

        $this->audit->log('event.event.deleted', $event, data: ['name' => $event->name]);
        $this->invitations->revokeAllForTarget(EventManagerInvitationType::CODE, $event);
        foreach ($this->em->getRepository(Activity::class)->findBy(['organizerEvent' => $event]) as $activity) {
            $this->invitations->revokeAllForTarget(GuestHostInvitationType::CODE, $activity);
        }
        $event->cover = null;
        $this->em->flush();
        $removed = [];
        foreach ($this->em->getRepository(StoredFile::class)->findBy(['event' => $event]) as $file) {
            $removed[] = $this->files->remove($file);
        }
        $this->em->remove($event);
        $this->em->flush();

        return $removed;
    }

    private function richText(?string $html): ?string
    {
        if (null === $html || '' === trim($html)) {
            return null;
        }
        $clean = trim($this->sanitizer->sanitize($html));

        return '' === $clean ? null : $clean;
    }

    private static function blankToNull(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }

    /**
     * @param class-string $class
     *
     * @return array{code: string, objectType: string, objectId: null, label: string, count: int}
     */
    private static function blocker(string $code, string $class, int $count): array
    {
        return ['code' => $code, 'objectType' => substr($class, (int) strrpos($class, '\\') + 1), 'objectId' => null, 'label' => (string) $count, 'count' => $count];
    }

    private static function slugTaken(): ApiProblemException
    {
        return ApiProblemException::conflict('slug_taken', 'Cette adresse publique est déjà utilisée par un évènement publié.');
    }

    private static function invalidState(): ApiProblemException
    {
        return ApiProblemException::conflict('invalid_state', 'L\'évènement n\'est pas dans l\'état attendu.');
    }
}
