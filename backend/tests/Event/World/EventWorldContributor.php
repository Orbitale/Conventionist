<?php

declare(strict_types=1);

namespace App\Tests\Event\World;

use App\Domain\File\FileStorage;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\StoredFile;
use App\Entity\TimeSlot;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\Volunteer;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\Services;
use App\Tests\Security\World\MatrixWorld;
use App\Tests\Security\World\WorldContributor;
use App\Tests\Venue\World\VenueWorldContributor;

/**
 * Monde de référence du chantier C3a (évènements et programme), aux noms de
 * `tests/Security/matrix-drafts/WORLD-NEEDS.md`.
 *
 * | Nom | Contenu |
 * |---|---|
 * | `eventA` (complété) | publié, **programme publié**, tous les champs facultatifs, ouvertures actives |
 * | `eventA2` (complété) | brouillon nu, tous les champs facultatifs (liste de contrôle complète) |
 * | `eventUnscheduledA` | publié, programme **non** publié, une séance visible (`sessionUnscheduledA`) |
 * | `eventPastA` | publié, terminé, une inscription et une candidature |
 * | `eventArchivedA` | archivé |
 * | `eventCoverA`, `eventManagerSpareA` | couverture de `eventA` ; gestionnaire en plus (compte hors acteurs) |
 * | `eventCoverA2`, `eventCoverUnscheduledA`, `eventCoverPastA`, `eventCoverArchivedA` | couvertures des autres évènements |
 * | `timeSlotEmptyA` | créneau vide et proposable, jour 1, salle `locationRoomA`, 18 h–19 h |
 * | `sessionA` | 14 h–16 h, `locationRoomA`, sur inscription **ouverte**, jauge 12, animateurs AN et CO_HOST |
 * | `sessionClosedA` | 16 h–18 h, mêmes animateurs, inscriptions fermées |
 * | `sessionOtherA` | 14 h–16 h, `locationUnplacedA`, animateur AN_OTHER |
 * | `sessionCancelledA` | annulée avec motif, 20 h–21 h, `locationRoomA` |
 * | `organizationActivityA`, `organizationActivityUnusedA` | activités de l'organisation (la première porte `sessionOrganizationA`, jour 2) |
 * | `timeSlotEmptyB`, `sessionB`, `organizationActivityB` | symétriques sur `eventB` |
 *
 * Les heures sont celles de Paris ; `eventA` commence à 12 h (socle : dans 30 jours).
 *
 * **Objets des chantiers C3b et C4** dont ces séances ont besoin (proposition placée, inscrits,
 * candidatures) : créés ici au minimum, sous les noms de `WORLD-NEEDS-b.md`, **seulement s'ils
 * n'existent pas encore** — `activityA`, `activityHostCoA`, `proposalA`, `activityOtherA`,
 * `proposalOtherA`, `activityPendingA`, `proposalPendingA`, `registrationA`, `registrationOtherA`,
 * `volunteerA`, `volunteerUnassignedA`, `volunteerPendingA`, `volunteerDeclinedA`, `volunteerB`.
 * Les contributeurs de C3b et C4 les **complètent** (`$world->get(...)`) au lieu de les recréer.
 *
 * Toutes les versions valent 1 : les objets du socle sont complétés en SQL, sans incrément.
 */
final class EventWorldContributor implements WorldContributor
{
    private const array ARCHIVABLE = ['eventA', 'eventA2', 'eventUnscheduledA'];

    public function order(): int
    {
        return 20;
    }

    public function build(MatrixWorld $world): void
    {
        $em = $world->em();
        $now = $world->now();
        /** @var Event $eventA */
        $eventA = $world->get('eventA');
        /** @var Event $eventA2 */
        $eventA2 = $world->get('eventA2');
        /** @var Event $eventB */
        $eventB = $world->get('eventB');
        /** @var Venue $venueA */
        $venueA = $world->get('venueA');
        $ge = $world->user(Actor::GE);

        // ---- Évènements du lieu A ----
        $cover = $this->cover($world, 'eventCoverA', $eventA);
        $em->flush();
        $settings = [
            'description' => '<p>Le festival</p>',
            'ticketing_url' => 'https://billetterie.example.org/festival-a',
            'contact_email' => 'contact@festival-a.example.org',
            'proposals_open' => true,
            'registrations_open' => true,
            'volunteer_applications_open' => true,
            'hosts_manage_registrations' => true,
            'proposals_deadline' => self::sql($eventA->startsAt),
            'registrations_open_at' => self::sql($now->modify('-1 day')),
            'volunteer_applications_deadline' => self::sql($eventA->startsAt),
            'max_concurrent_seats' => 4,
        ];
        $types = ['proposals_open' => 'boolean', 'registrations_open' => 'boolean', 'volunteer_applications_open' => 'boolean', 'hosts_manage_registrations' => 'boolean', 'schedule_published' => 'boolean'];
        $connection = $em->getConnection();
        $connection->update('event', $settings + ['schedule_published' => true, 'cover_id' => $cover->id->toRfc4122()], ['id' => $eventA->id->toRfc4122()], $types);
        $connection->update('event', ['description' => '<p>Rencontres en préparation</p>', 'ticketing_url' => 'https://billetterie.example.org/rencontres-a', 'contact_email' => 'contact@rencontres-a.example.org'] + [
            'proposals_deadline' => self::sql($eventA2->startsAt),
            'volunteer_applications_deadline' => self::sql($eventA2->startsAt),
        ] + $settings, ['id' => $eventA2->id->toRfc4122()], $types);
        $connection->update('event', ['description' => '<p>Le festival B</p>', 'schedule_published' => true, 'registrations_open' => true, 'proposals_open' => true, 'volunteer_applications_open' => true], ['id' => $eventB->id->toRfc4122()], $types);
        $em->refresh($eventA);
        $em->refresh($eventA2);
        $em->refresh($eventB);

        $unscheduled = $this->event($world, 'eventUnscheduledA', $venueA, 'Festival A — édition off', 'festival-a-off', $now->modify('+10 days'), $now->modify('+11 days'), EventStatus::Published, $ge);
        $past = $this->event($world, 'eventPastA', $venueA, 'Festival A 2026', 'festival-a-2026', $now->modify('-10 days'), $now->modify('-8 days'), EventStatus::Published, $ge);
        $past->schedulePublished = true;
        $archived = $this->event($world, 'eventArchivedA', $venueA, 'Festival A 2025', 'festival-a-2025', $now->modify('-400 days'), $now->modify('-398 days'), EventStatus::Archived, $ge);
        $em->flush();
        // Couvertures : posées en SQL, pour que chaque évènement garde la version 1.
        foreach (['eventCoverA2' => $eventA2, 'eventCoverUnscheduledA' => $unscheduled, 'eventCoverPastA' => $past, 'eventCoverArchivedA' => $archived] as $coverName => $event) {
            $file = $this->cover($world, $coverName, $event);
            $em->flush();
            $connection->update('event', ['cover_id' => $file->id->toRfc4122()], ['id' => $event->id->toRfc4122()]);
            $em->refresh($event);
        }

        $spare = $world->api->createUser('event-manager-spare-a@matrix.test', displayName: 'Gestionnaire en plus de l\'évènement A');
        $spareRow = new EventManager($eventA, $spare, $now->modify('+1 minute'));
        $em->persist($spareRow);
        $world->set('eventManagerSpareA', $spareRow);

        // ---- Programme de l'évènement A (jour 1 : début à 12 h, heure de Paris) ----
        /** @var Location $room */
        $room = $world->get('locationRoomA');
        /** @var Location $otherRoom */
        $otherRoom = $world->get('locationUnplacedA');
        $start = $eventA->startsAt;

        $an = $world->user(Actor::AN);
        $coHost = $world->user(Actor::CO_HOST);
        $activityA = $this->hostActivity($world, 'activityA', 'Les Ombres d\'Esteren', ActivityType::RolePlayingGame, [$an, $coHost], ['activityHostCoA' => $coHost]);
        $proposalA = $this->proposal($world, 'proposalA', $activityA, $eventA, $an, ProposalStatus::Placed, 2);
        $activityOther = $this->hostActivity($world, 'activityOtherA', 'Tournoi de belote', ActivityType::BoardGame, [$world->user(Actor::AN_OTHER)]);
        $proposalOther = $this->proposal($world, 'proposalOtherA', $activityOther, $eventA, $world->user(Actor::AN_OTHER), ProposalStatus::Placed, 1);
        $activityPending = $this->hostActivity($world, 'activityPendingA', 'Atelier d\'écriture', ActivityType::Workshop, [$world->user(Actor::AN_PENDING)]);
        $this->proposal($world, 'proposalPendingA', $activityPending, $eventA, $world->user(Actor::AN_PENDING), ProposalStatus::Submitted, 1);

        $sessionA = $this->session($world, 'sessionA', $eventA, $activityA, $proposalA, $room, $start->modify('+2 hours'), $start->modify('+4 hours'), [$an, $coHost], open: true);
        $this->session($world, 'sessionClosedA', $eventA, $activityA, $proposalA, $room, $start->modify('+4 hours'), $start->modify('+6 hours'), [$an, $coHost], open: false);
        $sessionOther = $this->session($world, 'sessionOtherA', $eventA, $activityOther, $proposalOther, $otherRoom, $start->modify('+2 hours'), $start->modify('+4 hours'), [$world->user(Actor::AN_OTHER)], open: true);

        $empty = new TimeSlot($eventA, $room, $start->modify('+6 hours'), $start->modify('+7 hours'));
        $empty->proposable = true;
        $empty->equipment = 'Vidéoprojecteur';
        $em->persist($empty);
        $world->set('timeSlotEmptyA', $empty);

        $organizationActivity = $this->organizationActivity($world, 'organizationActivityA', $eventA, 'Cérémonie d\'ouverture');
        $this->organizationActivity($world, 'organizationActivityUnusedA', $eventA, 'Loto de clôture');

        $cancelled = new Session($eventA, $organizationActivity, 'Concert annulé', ActivityType::Concert, $start->modify('+8 hours'), $start->modify('+9 hours'), $room, $now);
        $cancelled->description = '<p>Concert du soir</p>';
        $cancelled->audience = 'Tout public';
        $cancelled->capacity = 40;
        $cancelled->maxGroupSize = 4;
        $cancelled->attendeeMessage = 'Ouverture des portes 15 minutes avant';
        $cancelled->status = SessionStatus::Cancelled;
        $cancelled->cancellationReason = 'Artiste indisponible';
        $cancelled->cancelledAt = $now;
        $em->persist($cancelled);
        $this->host($world, $cancelled, 'L\'équipe du festival', null, 0);
        $world->set('sessionCancelledA', $cancelled);

        // Jour 2, 14 h–15 h : la séance de l'activité de l'organisation (la salle libre reste sans créneau).
        $this->session($world, 'sessionOrganizationA', $eventA, $organizationActivity, null, $otherRoom, $start->modify('+26 hours'), $start->modify('+27 hours'), [], open: false, hostName: 'L\'équipe du festival');

        // ---- Inscriptions et candidatures minimales (complétées par C3b et C4) ----
        $this->registration($world, 'registrationA', $sessionA, $world->user(Actor::PA_OWNER), 2);
        $this->registration($world, 'registrationOtherA', $sessionOther, $world->user(Actor::PA_OTHER), 1);
        $this->volunteer($world, 'volunteerA', $eventA, $world->user(Actor::BE_ASSIGNED), VolunteerStatus::Accepted);
        $this->volunteer($world, 'volunteerUnassignedA', $eventA, $world->user(Actor::BE_UNASSIGNED), VolunteerStatus::Accepted);
        $this->volunteer($world, 'volunteerPendingA', $eventA, $world->user(Actor::BE_PENDING), VolunteerStatus::Pending);
        $this->volunteer($world, 'volunteerDeclinedA', $eventA, $world->user(Actor::BE_DECLINED), VolunteerStatus::Declined);
        $this->volunteer($world, 'volunteerB', $eventB, $world->user(Actor::BE_OTHER_EVENT), VolunteerStatus::Accepted);

        // ---- Autres évènements du lieu A ----
        $unscheduledActivity = $this->organizationActivity($world, 'organizationActivityUnscheduledA', $unscheduled, 'Soirée jeux');
        $this->session($world, 'sessionUnscheduledA', $unscheduled, $unscheduledActivity, null, $room, $unscheduled->startsAt->modify('+2 hours'), $unscheduled->startsAt->modify('+4 hours'), [], open: false, hostName: 'Les bénévoles');

        $pastActivity = $this->organizationActivity($world, 'organizationActivityPastA', $past, 'Rétrospective');
        $pastSession = $this->session($world, 'sessionPastA', $past, $pastActivity, null, $room, $past->startsAt->modify('+2 hours'), $past->startsAt->modify('+4 hours'), [], open: false, hostName: 'Les bénévoles');
        $visitor = $world->api->createUser('event-past-visitor-a@matrix.test', displayName: 'Visiteuse de l\'édition passée');
        $this->registration($world, 'registrationPastA', $pastSession, $visitor, 2);
        $this->volunteer($world, 'volunteerPastA', $past, $visitor, VolunteerStatus::Accepted);

        // ---- Association B (symétrique, étanchéité) ----
        /** @var Location $roomB */
        $roomB = $world->get('locationRoomB');
        $startB = $eventB->startsAt;
        $organizationActivityB = $this->organizationActivity($world, 'organizationActivityB', $eventB, 'Cérémonie d\'ouverture B');
        $this->session($world, 'sessionB', $eventB, $organizationActivityB, null, $roomB, $startB->modify('+2 hours'), $startB->modify('+4 hours'), [], open: true, hostName: 'L\'équipe du festival B');
        $emptyB = new TimeSlot($eventB, $roomB, $startB->modify('+6 hours'), $startB->modify('+7 hours'));
        $emptyB->proposable = true;
        $emptyB->equipment = 'Vidéoprojecteur';
        $em->persist($emptyB);
        $world->set('timeSlotEmptyB', $emptyB);

        $em->flush();

        // ---- Valeurs nommées ----
        $zone = new \DateTimeZone($eventA->timezone);
        $iso = static fn (\DateTimeImmutable $instant): string => $instant->setTimezone($zone)->format(\DATE_ATOM);
        $world->set('eventAStartsAt', $iso($eventA->startsAt));
        $world->set('eventAEndsAt', $iso($eventA->endsAt));
        $world->set('eventAOpensAt', $iso($now->modify('-1 day')));
        $world->set('eventADay1', $eventA->startsAt->setTimezone($zone)->format('Y-m-d'));
        $world->set('eventADay2', $eventA->startsAt->setTimezone($zone)->modify('+1 day')->format('Y-m-d'));
        $world->set('newEventStartsAt', $iso($now->modify('+90 days')));
        $world->set('newEventEndsAt', $iso($now->modify('+92 days')));
        $world->set('freeRangeAStartsAt', $iso($start->modify('+1 hour')));
        $world->set('freeRangeAEndsAt', $iso($start->modify('+2 hours')));
        $world->set('timeSlotEmptyAStartsAt', $iso($empty->startsAt));
        $world->set('timeSlotEmptyAEndsAt', $iso($empty->endsAt));
        $world->set('timeSlotEmptyALocation', $room->id->toRfc4122());
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        $em = $world->em();
        $connection = $em->getConnection();
        $eventA = $world->scalar('eventA');
        $now = $world->now();

        $archive = static function () use ($world, $connection): int {
            foreach (self::ARCHIVABLE as $name) {
                $connection->update('event', ['status' => EventStatus::Archived->value], ['id' => $world->scalar($name)]);
            }

            return \count(self::ARCHIVABLE);
        };
        $onEventA = static fn (string $column, string|bool $value): int|string => $connection->update('event', [$column => $value], ['id' => $eventA], \is_bool($value) ? [$column => 'boolean'] : []);

        $em->flush();
        $handled = match (true) {
            'event' === $resource && 'event_archived' === $state => $archive(),
            \in_array($resource, ['event-public', 'timeslot', 'organization-activity', 'event-session', 'schedule-public'], true) => match ($state) {
                'event_archived' => $onEventA('status', EventStatus::Archived->value),
                'event_draft' => $onEventA('status', EventStatus::Draft->value),
                'schedule_unpublished' => $onEventA('schedule_published', false),
                'event_finished' => $onEventA('starts_at', self::sql($now->modify('-3 days'))) + $onEventA('ends_at', self::sql($now->modify('-1 day'))),
                'host_management_off' => $onEventA('hosts_manage_registrations', false),
                'session_hidden' => $connection->update('session', ['visible' => false], ['id' => $world->scalar('sessionA')], ['visible' => 'boolean']),
                default => null,
            },
            default => null,
        };
        if (null === $handled) {
            return false;
        }
        $em->clear();

        return true;
    }

    private static function sql(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }

    private function event(MatrixWorld $world, string $name, Venue $venue, string $label, string $slug, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, EventStatus $status, User $manager): Event
    {
        $event = new Event($venue, $label, $slug, $startsAt, $endsAt, 'Europe/Paris', $world->now());
        $event->status = $status;
        $event->description = '<p>'.$label.'</p>';
        $event->ticketingUrl = 'https://billetterie.example.org/'.$slug;
        $event->contactEmail = 'contact@'.$slug.'.example.org';
        $event->proposalsDeadline = $startsAt;
        $event->registrationsOpenAt = $startsAt->modify('-30 days');
        $event->volunteerApplicationsDeadline = $startsAt;
        $event->maxConcurrentSeats = 4;
        $world->em()->persist($event);
        $world->em()->persist(new EventManager($event, $manager, $world->now()));
        $world->set($name, $event);

        return $event;
    }

    private function cover(MatrixWorld $world, string $name, Event $event): StoredFile
    {
        $storage = Services::get($world->container, FileStorage::class);
        $storageName = sha1('matrix-world-'.$name);
        $bytes = VenueWorldContributor::png();
        $path = $storage->path($storageName);
        if (!is_file($path)) {
            @mkdir(\dirname($path), 0o750, true);
            file_put_contents($path, $bytes);
        }
        $file = new StoredFile($storageName, StoredFilePurpose::EventCover, 'image/png', 16, 16, \strlen($bytes), $world->now());
        $file->event = $event;
        $world->em()->persist($file);
        $world->set($name, $file);

        return $file;
    }

    /**
     * @param list<User>          $hosts
     * @param array<string, User> $namedRows nom de monde => animateur dont la ligne `ActivityHost` est nommée
     */
    private function hostActivity(MatrixWorld $world, string $name, string $label, ActivityType $type, array $hosts, array $namedRows = []): Activity
    {
        if ($world->has($name)) {
            /** @var Activity $existing */
            $existing = $world->get($name);

            return $existing;
        }
        $activity = new Activity($label, $type, $world->now());
        $activity->description = '<p>'.$label.'</p>';
        $activity->audience = 'À partir de 12 ans';
        $activity->maxParticipants = 12;
        $activity->requiredEquipment = 'Une grande table';
        $world->em()->persist($activity);
        foreach ($hosts as $host) {
            $row = new ActivityHost($activity, $host, $world->now());
            $world->em()->persist($row);
            $rowName = array_search($host, $namedRows, true);
            if (\is_string($rowName) && !$world->has($rowName)) {
                $world->set($rowName, $row);
            }
        }
        $world->set($name, $activity);

        return $activity;
    }

    private function proposal(MatrixWorld $world, string $name, Activity $activity, Event $event, User $author, ProposalStatus $status, int $sessions): Proposal
    {
        if ($world->has($name)) {
            /** @var Proposal $existing */
            $existing = $world->get($name);

            return $existing;
        }
        $proposal = new Proposal($activity, $event, $world->now());
        $proposal->submittedBy = $author;
        $proposal->status = $status;
        $proposal->desiredSessionCount = $sessions;
        $proposal->message = 'Disponible tout le week-end';
        if (ProposalStatus::Submitted !== $status) {
            $proposal->organizerMessage = 'Avec plaisir';
            $proposal->decidedAt = $world->now();
        }
        $world->em()->persist($proposal);
        $world->set($name, $proposal);

        return $proposal;
    }

    private function organizationActivity(MatrixWorld $world, string $name, Event $event, string $label): Activity
    {
        $activity = new Activity($label, ActivityType::Other, $world->now());
        $activity->organizerEvent = $event;
        $activity->description = '<p>'.$label.'</p>';
        $activity->audience = 'Tout public';
        $activity->hostDisplayName = 'L\'équipe du festival';
        $activity->proposable = false;
        $world->em()->persist($activity);
        $world->set($name, $activity);

        return $activity;
    }

    /**
     * Séance planifiée sur un créneau neuf, tous les champs facultatifs renseignés.
     *
     * @param list<User> $hosts animateurs validés (copie figée)
     */
    private function session(MatrixWorld $world, string $name, Event $event, Activity $activity, ?Proposal $proposal, Location $location, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, array $hosts, bool $open, ?string $hostName = null): Session
    {
        $em = $world->em();
        $slot = new TimeSlot($event, $location, $startsAt, $endsAt);
        $slot->equipment = 'Sonorisation';
        $em->persist($slot);
        $world->set(str_replace('session', 'timeSlot', $name), $slot);

        $session = new Session($event, $activity, $activity->name, $activity->type, $startsAt, $endsAt, $location, $world->now());
        $session->timeSlot = $slot;
        $session->proposal = $proposal;
        $session->description = $activity->description;
        $session->audience = $activity->audience;
        $session->access = SessionAccess::Registration;
        $session->registrationsOpen = $open;
        $session->capacity = 12;
        $session->maxGroupSize = 4;
        $session->attendeeMessage = 'Rendez-vous à l\'accueil';
        $em->persist($session);
        $position = 0;
        if (null !== $hostName) {
            $this->host($world, $session, $hostName, null, $position++);
        }
        foreach ($hosts as $host) {
            $this->host($world, $session, $host->getDisplayName(), $host, $position++);
        }
        $world->set($name, $session);

        return $session;
    }

    private function host(MatrixWorld $world, Session $session, string $displayName, ?User $user, int $position): void
    {
        $host = new SessionHost($session, $displayName);
        $host->user = $user;
        $host->position = $position;
        $world->em()->persist($host);
    }

    private function registration(MatrixWorld $world, string $name, Session $session, User $user, int $partySize): void
    {
        if ($world->has($name)) {
            return;
        }
        $registration = new Registration($session, $user->getDisplayName(), $partySize, RegistrationStatus::Confirmed, RegistrationOrigin::Public, 'fr', $world->now());
        $registration->user = $user;
        $world->em()->persist($registration);
        $world->set($name, $registration);
    }

    private function volunteer(MatrixWorld $world, string $name, Event $event, User $user, VolunteerStatus $status): void
    {
        if ($world->has($name)) {
            return;
        }
        $volunteer = new Volunteer($event, $user->getDisplayName(), $status, VolunteerOrigin::Public, 'fr', $world->now());
        $volunteer->user = $user;
        if (VolunteerStatus::Pending !== $status) {
            $volunteer->decidedAt = $world->now();
        }
        $world->em()->persist($volunteer);
        $world->set($name, $volunteer);
    }
}
