<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Domain\File\FileStorage;
use App\Domain\Schedule\Seats;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\BadgeEntrySource;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\LocationType;
use App\Entity\Enum\MapShape;
use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\EventMap;
use App\Entity\Location;
use App\Entity\MapElement;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\ShiftAssignment;
use App\Entity\StoredFile;
use App\Entity\TeamLead;
use App\Entity\TimeSlot;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Entity\VenueMap;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Entity\VolunteerTeam;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Second lieu des données d'exemple (DEMO-01), la « Halle aux blés », et l'évènement qui s'y tient
 * **le jour de la date de référence** : ouvert la veille, il finit le lendemain. Le public y voit un
 * programme en cours, les bénévoles et les animateurs ont des pointages à faire.
 *
 * L'évènement principal, à venir, reste celui des fixtures de chaque domaine. **Aucune alerte
 * EVT-10 ici** : tous les créneaux bénévoles sont pourvus et personne n'anime deux séances à la fois.
 */
final class LiveEventFixtures extends Fixture implements DependentFixtureInterface
{
    public const string SLUG = 'rencontres-ludiques';

    private const int MAP_WIDTH = 1200;
    private const int MAP_HEIGHT = 800;

    /** code => [type, nom, parent, capacité, accessibilité] */
    private const array LOCATIONS = [
        'floor' => [LocationType::Floor, 'Halle', null, null, null],
        'nave' => [LocationType::Room, 'Nef centrale', 'floor', 300, 'De plain-pied, larges allées.'],
        'millers' => [LocationType::Room, 'Salle des Meuniers', 'floor', 40, 'De plain-pied.'],
        'attic' => [LocationType::Room, 'Salle du Grenier', 'floor', 25, 'Rampe d\'accès côté cour.'],
        'booth-1' => [LocationType::Booth, 'Stand A', 'nave', 4, null],
        'booth-2' => [LocationType::Booth, 'Stand B', 'nave', 4, null],
    ];

    /** Rectangles relatifs du plan, et numéros dans l'ordre PLAN-07. */
    private const array SHAPES = [
        'nave' => [0.05, 0.08, 0.58, 0.90],
        'millers' => [0.63, 0.08, 0.95, 0.45],
        'attic' => [0.63, 0.52, 0.95, 0.90],
        'booth-1' => [0.10, 0.62, 0.25, 0.82],
        'booth-2' => [0.33, 0.62, 0.48, 0.82],
    ];
    private const array NUMBERS = ['millers' => 1, 'nave' => 2, 'booth-1' => 3, 'booth-2' => 4, 'attic' => 5];

    /** code => [nom, type, description, public visé, jauge conseillée, animateur en texte libre, animatrice AN] */
    private const array ACTIVITIES = [
        'opening' => ['Ouverture des Rencontres', ActivityType::Other, '<p>Accueil, présentation des clubs et du programme.</p>', 'Tout public', null, 'L\'équipe des Rencontres', false],
        'library' => ['Ludothèque géante', ActivityType::BoardGame, '<p>Deux cents jeux en accès libre, avec des bénévoles pour expliquer les règles.</p>', 'Tout public', null, 'La ludothèque', false],
        'tournament' => ['Tournoi de cartes', ActivityType::BoardGame, '<p>Rondes suisses, lots pour tout le monde.</p>', 'À partir de 10 ans', 32, 'Le club des Meuniers', false],
        'campaign' => ['Partie d\'essai : le Phare des brumes', ActivityType::RolePlayingGame, '<p>Une enquête maritime, personnages fournis.</p>', 'À partir de 12 ans', 6, null, true],
        'talk' => ['Dans l\'atelier d\'une illustratrice', ActivityType::Talk, '<p>Comment naissent les images d\'un jeu.</p>', 'Tout public', 25, 'Une illustratrice invitée', false],
        'concert' => ['Bal des mondes', ActivityType::Concert, '<p>Musiques à danser, initiation aux pas en début de soirée.</p>', 'Tout public', 150, 'Le Grand Orchestre de poche', false],
        'prototype' => ['Atelier : crée ton jeu', ActivityType::Workshop, '<p>Cartes blanches, dés et feutres : repars avec ton prototype.</p>', 'À partir de 8 ans', 12, 'La ludothèque', false],
    ];

    /** code => [activité, emplacement, début, fin, entrée libre, exclusif], jours relatifs à la date de référence */
    private const array SESSIONS = [
        'opening' => ['opening', 'nave', '-1 day 10:00', '-1 day 11:00', true, true],
        'library-1' => ['library', 'nave', '-1 day 11:00', '-1 day 20:00', true, false],
        'tournament-1' => ['tournament', 'millers', '-1 day 14:00', '-1 day 18:00', false, true],
        'library-2' => ['library', 'nave', 'today 10:00', 'today 20:00', true, false],
        'campaign' => ['campaign', 'attic', 'today 10:30', 'today 13:00', false, true],
        'tournament-2' => ['tournament', 'millers', 'today 14:00', 'today 18:00', false, true],
        'talk' => ['talk', 'attic', 'today 16:00', 'today 17:30', false, true],
        'concert' => ['concert', 'nave', 'today 20:30', 'today 23:30', false, true],
        'library-3' => ['library', 'nave', '+1 day 10:00', '+1 day 17:00', true, false],
        'prototype' => ['prototype', 'millers', '+1 day 10:00', '+1 day 12:00', false, true],
        'tournament-final' => ['tournament', 'millers', '+1 day 14:00', '+1 day 17:00', false, true],
    ];

    /** [séance, compte, nom, effectif, origine, présence pointée] */
    private const array REGISTRATIONS = [
        ['tournament-1', 'PA', 'Paola Participante', 1, RegistrationOrigin::Public, true],
        ['tournament-1', null, 'Famille Nguyen', 4, RegistrationOrigin::Manager, true],
        ['tournament-1', null, 'Élodie Roux', 1, RegistrationOrigin::Host, false],
        ['campaign', 'PA', 'Paola Participante', 2, RegistrationOrigin::Public, false],
        ['campaign', null, 'Maxime Blanc', 3, RegistrationOrigin::Host, false],
        ['tournament-2', null, 'Club de Riom', 18, RegistrationOrigin::Manager, false],
        ['talk', 'BE', 'Bastien Bénévole', 1, RegistrationOrigin::Public, false],
        ['concert', 'PA', 'Paola Participante', 3, RegistrationOrigin::Public, false],
        ['concert', null, 'Famille Nguyen', 4, RegistrationOrigin::Manager, false],
        ['prototype', 'PA', 'Paola Participante', 2, RegistrationOrigin::Public, false],
        ['tournament-final', null, 'Club de Riom', 8, RegistrationOrigin::Manager, false],
    ];

    /** [poste, début, fin, minimum, maximum, bénévoles affectés] ; les créneaux de la veille sont pointés. */
    private const array SHIFTS = [
        ['desk', '-1 day 09:30', '-1 day 14:00', 2, 3, ['BE', 'ines']],
        ['bar', '-1 day 12:00', '-1 day 18:00', 1, 2, ['malik']],
        ['desk', 'today 09:30', 'today 14:00', 2, 3, ['BE', 'ines']],
        ['desk', 'today 14:00', 'today 20:00', 1, 3, ['malik']],
        ['bar', 'today 18:00', 'today 23:30', 1, 2, ['ines']],
        ['desk', '+1 day 09:30', '+1 day 14:00', 1, 3, ['malik']],
        ['bar', '+1 day 12:00', '+1 day 17:00', 1, 2, ['ines']],
    ];

    public function __construct(private readonly ReferenceDate $referenceDate, private readonly FileStorage $storage)
    {
    }

    public function getDependencies(): array
    {
        return [AccountFixtures::class];
    }

    public function load(ObjectManager $manager): void
    {
        $venueCreatedAt = $this->at('-70 days 09:00');
        $venue = new Venue('Halle aux blés', '3 place du Marché', $venueCreatedAt);
        $venue->city = 'Riom';
        $venue->contactDetails = 'halle@demo.invalid';
        $venue->accessInfo = 'À cinq minutes à pied de la gare.';
        $venue->accessibilityInfo = 'Bâtiment de plain-pied, sanitaires adaptés, boucle magnétique à l\'accueil.';
        $manager->persist($venue);
        foreach (['GL', 'AD'] as $role) {
            $manager->persist(new VenueManager($venue, $this->account($role), $venueCreatedAt));
        }
        $manager->persist(new VenueAuthorizedOrganizer($venue, $this->account('GE'), $venueCreatedAt->modify('+1 day')));

        $this->places($manager, $venue);
        $map = $this->map($manager, $venue, $venueCreatedAt);

        $event = new Event($venue, 'Rencontres ludiques', self::SLUG, $this->at('-1 day 10:00'), $this->at('+1 day 18:00'), EventFixtures::TIMEZONE, $this->at('-50 days 09:00'));
        $event->status = EventStatus::Published;
        $event->schedulePublished = true;
        $event->description = '<p>Trois jours pour jouer, écouter et danser. <strong>C\'est en ce moment !</strong></p>';
        $event->contactEmail = 'rencontres@demo.invalid';
        $event->registrationsOpen = true;
        $manager->persist($event);
        foreach (['GE', 'AD'] as $role) {
            $manager->persist(new EventManager($event, $this->account($role), $event->createdAt));
        }
        $manager->persist(new EventMap($event, $map));

        $this->schedule($manager, $event);
        $this->registrations($manager);
        $this->volunteering($manager, $event);

        $partners = new BadgeType($event, 'Partenaires', 'PARTENAIRE', '#198038');
        $partners->position = 2;
        $manager->persist($partners);
        foreach (['Ville de Riom', 'Club des Meuniers'] as $name) {
            $manager->persist(new BadgeEntry($partners, BadgeEntrySource::Manual, $name, $this->at('-4 days 10:00')));
        }

        $manager->flush();
    }

    private function places(ObjectManager $manager, Venue $venue): void
    {
        $positions = [];
        foreach (self::LOCATIONS as $code => [$type, $name, $parent, $capacity, $accessibility]) {
            $place = new Location($venue, $type, $name);
            $place->parent = null === $parent ? null : $this->place($parent);
            $place->position = $positions[$parent ?? ''] ?? 0;
            $positions[$parent ?? ''] = $place->position + 1;
            $place->capacity = $capacity;
            $place->accessibilityNotes = $accessibility;
            $manager->persist($place);
            $this->addReference('live-place-'.$code, $place);
        }
    }

    private function map(ObjectManager $manager, Venue $venue, \DateTimeImmutable $createdAt): VenueMap
    {
        [$storageName, $size] = FixtureImage::store($this->storage, 'fixtures-venue-map-live', FixtureImage::floorPlan(self::SHAPES, self::MAP_WIDTH, self::MAP_HEIGHT));
        $file = new StoredFile($storageName, StoredFilePurpose::MapBackground, 'image/png', self::MAP_WIDTH, self::MAP_HEIGHT, $size, $createdAt);
        $file->venue = $venue;
        $manager->persist($file);

        $map = new VenueMap($venue, 'Halle', $file);
        $map->subject = $this->place('floor');
        $map->published = true;
        $manager->persist($map);
        foreach (self::SHAPES as $code => [$x1, $y1, $x2, $y2]) {
            $element = new MapElement($map, $this->place($code), MapShape::Polygon, [
                ['x' => $x1, 'y' => $y1], ['x' => $x2, 'y' => $y1], ['x' => $x2, 'y' => $y2], ['x' => $x1, 'y' => $y2],
            ]);
            $element->number = self::NUMBERS[$code];
            $manager->persist($element);
        }

        return $map;
    }

    private function schedule(ObjectManager $manager, Event $event): void
    {
        foreach (self::ACTIVITIES as $code => [$name, $type, $description, $audience, $max, $hostName, $withHost]) {
            $activity = new Activity($name, $type, $event->createdAt);
            $activity->organizerEvent = $event;
            $activity->proposable = false;
            $activity->description = $description;
            $activity->audience = $audience;
            $activity->maxParticipants = $max;
            $activity->hostDisplayName = $hostName;
            $manager->persist($activity);
            if ($withHost) {
                $manager->persist(new ActivityHost($activity, $this->account('AN'), $event->createdAt));
            }
            $this->addReference('live-activity-'.$code, $activity);
        }

        foreach (self::SESSIONS as $code => [$activityCode, $place, $from, $to, $free, $exclusive]) {
            $activity = $this->getReference('live-activity-'.$activityCode, Activity::class);
            $slot = new TimeSlot($event, $this->place($place), $this->at($from), $this->at($to));
            $slot->exclusive = $exclusive;
            $manager->persist($slot);

            $session = new Session($event, $activity, $activity->name, $activity->type, $slot->startsAt, $slot->endsAt, $slot->location, $event->createdAt);
            $session->timeSlot = $slot;
            $session->description = $activity->description;
            $session->audience = $activity->audience;
            $session->access = $free ? SessionAccess::Free : SessionAccess::Registration;
            $session->registrationsOpen = !$free;
            $session->capacity = $activity->maxParticipants;
            $session->maxGroupSize = Seats::groupSize(Seats::DEFAULT_GROUP_SIZE, $session->capacity);
            $manager->persist($session);

            $host = self::ACTIVITIES[$activityCode][6] ? $this->account('AN') : null;
            $line = new SessionHost($session, $host?->getDisplayName() ?? (string) $activity->hostDisplayName);
            $line->user = $host;
            $manager->persist($line);
            $this->addReference('live-session-'.$code, $session);
        }
    }

    private function registrations(ObjectManager $manager): void
    {
        foreach (self::REGISTRATIONS as $index => [$sessionCode, $account, $name, $size, $origin, $present]) {
            $session = $this->getReference('live-session-'.$sessionCode, Session::class);
            $registration = new Registration($session, $name, $size, RegistrationStatus::Confirmed, $origin, 'fr', $this->at(\sprintf('-%d days 18:30', 14 - $index)));
            $registration->user = null === $account ? null : $this->account($account);
            $registration->checkedInAt = $present ? $session->startsAt->modify('-10 minutes') : null;
            $manager->persist($registration);
        }
    }

    private function volunteering(ObjectManager $manager, Event $event): void
    {
        $team = new VolunteerTeam($event, 'Accueil et buvette', '#1f77b4');
        $team->description = 'Le point de rencontre de tout l\'évènement.';
        $manager->persist($team);
        $manager->persist(new TeamLead($team, $this->account('RE'), $this->at('-30 days 10:00')));

        foreach ([['desk', 'Accueil', 'Gilet à retirer au bureau.'], ['bar', 'Buvette', 'Caisse à compter à chaque relève.']] as $position => [$code, $name, $instructions]) {
            $post = new VolunteerPost($event, $name);
            $post->team = $team;
            $post->location = $this->place('nave');
            $post->instructions = $instructions;
            $post->position = $position;
            $manager->persist($post);
            $this->addReference('live-post-'.$code, $post);
        }

        $volunteer = $this->account('BE');
        $people = ['BE' => $this->person($manager, $event, $volunteer->getDisplayName(), $volunteer->getEmail())];
        $people['BE']->user = $volunteer;
        foreach (['ines' => 'Inès Fabre', 'malik' => 'Malik Garnier'] as $code => $name) {
            $people[$code] = $this->person($manager, $event, $name, $code.'@benevoles.invalid');
        }

        foreach (self::SHIFTS as [$post, $from, $to, $minimum, $maximum, $assigned]) {
            $shift = new VolunteerShift($this->getReference('live-post-'.$post, VolunteerPost::class), $event, $this->at($from), $this->at($to));
            $shift->minVolunteers = $minimum;
            $shift->maxVolunteers = $maximum;
            $manager->persist($shift);
            foreach ($assigned as $person) {
                $assignment = new ShiftAssignment($shift, $people[$person], AssignmentOrigin::Manager, $this->at('-9 days 18:00'));
                $assignment->createdBy = $this->account('GE');
                if (str_starts_with($from, '-')) {
                    $assignment->status = AssignmentStatus::Done;
                    $assignment->arrivedAt = $shift->startsAt->modify('-5 minutes');
                    $assignment->leftAt = $shift->endsAt->modify('+5 minutes');
                }
                $manager->persist($assignment);
            }
        }
    }

    private function person(ObjectManager $manager, Event $event, string $name, string $email): Volunteer
    {
        $volunteer = new Volunteer($event, $name, VolunteerStatus::Accepted, VolunteerOrigin::Public, 'fr', $this->at('-20 days 19:00'));
        $volunteer->emailCanonical = $email;
        $volunteer->decidedAt = $this->at('-18 days 09:00');
        $manager->persist($volunteer);

        return $volunteer;
    }

    private function place(string $code): Location
    {
        return $this->getReference('live-place-'.$code, Location::class);
    }

    private function account(string $role): User
    {
        return $this->getReference(AccountFixtures::ref($role), User::class);
    }

    private function at(string $offset): \DateTimeImmutable
    {
        return $this->referenceDate->at($offset, EventFixtures::TIMEZONE);
    }
}
