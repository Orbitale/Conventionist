<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Domain\Schedule\Seats;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\TimeSlot;
use App\Entity\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Programme de l'évènement principal des données d'exemple (DEMO-01) et de l'édition archivée.
 *
 * Références pour les autres domaines :
 *  - `ScheduleFixtures::session('<code>')` (`Session`) et `::activity('<code>')` (`Activity`) : voir
 *    `ACTIVITIES` et `SESSIONS` ; `::slot('<code>')` (`TimeSlot`) pour les créneaux vides ;
 *  - `ScheduleFixtures::PROPOSAL_PLACED` (`Proposal`) : la proposition placée d'Anouk (AN).
 *
 * **Alertes EVT-10** : ce programme contient l'unique `host_overlap` des données d'exemple — Anouk
 * anime `esteren-1` (14 h–18 h) et, invitée par l'organisation, `round-table` (17 h–18 h 30). Aucune
 * autre fixture ne doit en ajouter ; l'unique `shift_understaffed` vient du bénévolat.
 */
final class ScheduleFixtures extends Fixture implements DependentFixtureInterface
{
    public const string PROPOSAL_PLACED = 'proposal-placed-main';

    /** code => [nom, type, description, public visé, effectif conseillé, animateur en texte libre, animatrice AN] */
    private const array ACTIVITIES = [
        'esteren' => ['Les Ombres d\'Esteren', ActivityType::RolePlayingGame, '<p>Initiation au jeu de rôle dans un monde gothique. Personnages fournis.</p>', 'À partir de 14 ans', 6, null, true],
        'opening' => ['Cérémonie d\'ouverture', ActivityType::Other, '<p>Présentation du festival et des associations.</p>', 'Tout public', null, 'L\'équipe du festival', false],
        'games' => ['Espace jeux de société', ActivityType::BoardGame, '<p>Plus de cent jeux à découvrir, avec des bénévoles pour expliquer les règles.</p>', 'Tout public', null, 'La ludothèque', false],
        'concert' => ['Concert de musiques de films', ActivityType::Concert, '<p>Un quatuor reprend les grands thèmes du cinéma fantastique.</p>', 'Tout public', 150, 'Quatuor Méliès', false],
        'painting' => ['Atelier peinture de figurines', ActivityType::Workshop, '<p>Matériel fourni, repartez avec votre figurine.</p>', 'À partir de 8 ans', 12, 'Le club de figurines', false],
        'round-table' => ['Table ronde : écrire des mondes', ActivityType::Talk, '<p>Autrices et auteurs parlent de leur façon de bâtir un univers.</p>', 'Adultes et adolescents', 40, 'Trois autrices invitées', true],
        'night-game' => ['Nocturne : loups-garous', ActivityType::BoardGame, '<p>Partie géante jusqu\'au milieu de la nuit.</p>', 'À partir de 12 ans', 30, 'La ludothèque', false],
        'closing' => ['Tombola et clôture', ActivityType::Other, '<p>Tirage de la tombola, puis pot de l\'amitié.</p>', 'Tout public', null, 'L\'équipe du festival', false],
    ];

    /** code => [activité, emplacement, début, fin, entrée libre, exclusif] — jours relatifs à l'ouverture */
    private const array SESSIONS = [
        'opening' => ['opening', 'hall', '+30 days 10:30', '+30 days 11:30', true, true],
        'games-1' => ['games', 'hall', '+30 days 13:00', '+30 days 19:00', true, false],
        'esteren-1' => ['esteren', 'ada', '+30 days 14:00', '+30 days 18:00', false, true],
        'round-table' => ['round-table', 'grace', '+30 days 17:00', '+30 days 18:30', false, true],
        'painting-1' => ['painting', 'workshop', '+30 days 14:00', '+30 days 16:00', false, true],
        'night-game' => ['night-game', 'grace', '+30 days 22:00', '+31 days 01:00', false, true],
        'games-2' => ['games', 'hall', '+31 days 10:00', '+31 days 18:00', true, false],
        'esteren-2' => ['esteren', 'ada', '+31 days 14:00', '+31 days 18:00', false, true],
        'painting-2' => ['painting', 'workshop', '+31 days 10:00', '+31 days 12:00', false, true],
        'concert' => ['concert', 'hall', '+31 days 20:30', '+31 days 22:30', false, true],
        'closing' => ['closing', 'hall', '+32 days 16:30', '+32 days 18:00', true, true],
    ];

    /** Créneaux vides : code => [emplacement, début, fin, proposable, matériel] */
    private const array EMPTY_SLOTS = [
        'hedy-1' => ['hedy', '+30 days 14:00', '+30 days 18:00', true, 'Quatre tables de six'],
        'hedy-2' => ['hedy', '+31 days 14:00', '+31 days 18:00', true, 'Quatre tables de six'],
        'ada-3' => ['ada', '+32 days 10:00', '+32 days 12:00', true, 'Vidéoprojecteur'],
        'booth-1' => ['booth-1', '+30 days 14:00', '+30 days 16:00', true, null],
        'booth-2' => ['booth-2', '+30 days 14:00', '+30 days 16:00', false, null],
    ];

    public function __construct(private readonly ReferenceDate $referenceDate)
    {
    }

    public static function session(string $code): string
    {
        return 'schedule-session-'.$code;
    }

    public static function activity(string $code): string
    {
        return 'schedule-activity-'.$code;
    }

    public static function slot(string $code): string
    {
        return 'schedule-slot-'.$code;
    }

    public function getDependencies(): array
    {
        return [EventFixtures::class];
    }

    public function load(ObjectManager $manager): void
    {
        $event = $this->getReference(EventFixtures::MAIN, Event::class);
        $host = $this->getReference(AccountFixtures::ref('AN'), User::class);
        $createdAt = $this->at('-40 days 09:00');

        foreach (self::ACTIVITIES as $code => [$name, $type, $description, $audience, $max, $hostName, $withHost]) {
            $activity = new Activity($name, $type, $createdAt);
            $activity->description = $description;
            $activity->audience = $audience;
            $activity->maxParticipants = $max;
            $activity->hostDisplayName = $hostName;
            // « Esteren » est l'activité d'Anouk ; toutes les autres appartiennent à l'organisation.
            if ('esteren' !== $code) {
                $activity->organizerEvent = $event;
                $activity->proposable = false;
            } else {
                $activity->requiredEquipment = 'Une table et sept chaises';
            }
            $manager->persist($activity);
            if ($withHost) {
                $manager->persist(new ActivityHost($activity, $host, $createdAt));
            }
            $this->addReference(self::activity($code), $activity);
        }

        $proposal = new Proposal($this->getReference(self::activity('esteren'), Activity::class), $event, $this->at('-35 days 18:00'));
        $proposal->submittedBy = $host;
        $proposal->status = ProposalStatus::Placed;
        $proposal->desiredSessionCount = 2;
        $proposal->message = 'Disponible le vendredi et le samedi après-midi.';
        $proposal->organizerMessage = 'Avec plaisir, la salle Ada est à toi.';
        $proposal->decidedAt = $this->at('-28 days 10:00');
        $manager->persist($proposal);
        $this->addReference(self::PROPOSAL_PLACED, $proposal);

        foreach (self::SESSIONS as $code => [$activity, $location, $from, $to, $free, $exclusive]) {
            $slot = new TimeSlot($event, $this->place($location), $this->at($from), $this->at($to));
            $slot->exclusive = $exclusive;
            $manager->persist($slot);
            $session = $this->plan($manager, $event, $activity, $slot->location, $slot->startsAt, $slot->endsAt, $free);
            $session->timeSlot = $slot;
            $session->proposal = 'esteren' === $activity ? $proposal : null;
            $this->addReference(self::session($code), $session);
        }
        $this->getReference(self::session('concert'), Session::class)->attendeeMessage = 'Ouverture des portes à 20 h, placement libre.';
        // Une séance dont les inscriptions ne sont pas encore ouvertes, et une séance pas encore montrée.
        $this->getReference(self::session('painting-2'), Session::class)->registrationsOpen = false;
        $this->getReference(self::session('closing'), Session::class)->visible = false;

        // Une séance annulée : elle garde la trace de son horaire, son créneau a disparu.
        $cancelled = $this->plan($manager, $event, 'painting', $this->place('workshop'), $this->at('+32 days 10:00'), $this->at('+32 days 12:00'), false);
        $cancelled->status = SessionStatus::Cancelled;
        $cancelled->registrationsOpen = false;
        $cancelled->cancellationReason = 'Le matériel n\'est pas disponible le dimanche.';
        $cancelled->cancelledAt = $this->at('-2 days 11:00');
        $this->addReference(self::session('painting-cancelled'), $cancelled);

        foreach (self::EMPTY_SLOTS as $code => [$location, $from, $to, $proposable, $equipment]) {
            $slot = new TimeSlot($event, $this->place($location), $this->at($from), $this->at($to));
            $slot->proposable = $proposable;
            $slot->equipment = $equipment;
            $manager->persist($slot);
            $this->addReference(self::slot($code), $slot);
        }

        // L'édition archivée : une séance passée, pour l'historique.
        $archived = $this->getReference(EventFixtures::ARCHIVED, Event::class);
        $past = new Activity('Concert d\'ouverture', ActivityType::Concert, $archived->createdAt);
        $past->organizerEvent = $archived;
        $past->hostDisplayName = 'Quatuor Méliès';
        $past->proposable = false;
        $manager->persist($past);
        $this->addReference(self::activity('archived-concert'), $past);
        $slot = new TimeSlot($archived, $this->place('hall'), $this->at('-335 days 20:00'), $this->at('-335 days 22:00'));
        $manager->persist($slot);
        $session = $this->plan($manager, $archived, 'archived-concert', $slot->location, $slot->startsAt, $slot->endsAt, true);
        $session->timeSlot = $slot;
        $this->addReference(self::session('archived-concert'), $session);

        $manager->flush();
    }

    /**
     * Séance avec la copie figée des champs publics de l'activité et de ses animateurs (PROG-R6).
     */
    private function plan(ObjectManager $manager, Event $event, string $activityCode, Location $location, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, bool $free): Session
    {
        $activity = $this->getReference(self::activity($activityCode), Activity::class);
        $session = new Session($event, $activity, $activity->name, $activity->type, $startsAt, $endsAt, $location, $activity->createdAt);
        $session->description = $activity->description;
        $session->audience = $activity->audience;
        $session->access = $free ? SessionAccess::Free : SessionAccess::Registration;
        $session->registrationsOpen = !$free;
        $session->capacity = $activity->maxParticipants;
        $session->maxGroupSize = Seats::groupSize(Seats::DEFAULT_GROUP_SIZE, $session->capacity);
        $manager->persist($session);

        $position = 0;
        if (null !== $activity->hostDisplayName) {
            $line = new SessionHost($session, $activity->hostDisplayName);
            $line->position = $position++;
            $manager->persist($line);
        }
        if (self::ACTIVITIES[$activityCode][6] ?? false) {
            $host = $this->getReference(AccountFixtures::ref('AN'), User::class);
            $line = new SessionHost($session, $host->getDisplayName());
            $line->user = $host;
            $line->position = $position;
            $manager->persist($line);
        }

        return $session;
    }

    private function place(string $code): Location
    {
        return $this->getReference(VenueFixtures::location($code), Location::class);
    }

    private function at(string $offset): \DateTimeImmutable
    {
        return $this->referenceDate->at($offset, EventFixtures::TIMEZONE);
    }
}
