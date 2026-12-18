<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Enum\WishStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Session;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\TeamLead;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerRequest;
use App\Entity\VolunteerShift;
use App\Entity\VolunteerTeam;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Bénévolat de l'évènement principal (DEMO-01) : deux équipes (RE est responsable de l'accueil),
 * quatre postes, sept créneaux, des candidatures dans chaque état, une demande d'animatrice.
 *
 * Un seul créneau à venir est en manque : `welcome-2` (alerte `shift_understaffed` unique, EVT-10).
 * `COVERAGE` est la table attendue, vérifiée par `tests/Volunteer/VolunteerFixturesTest.php`.
 */
final class VolunteerFixtures extends Fixture implements DependentFixtureInterface
{
    /** code => [équipe, nom, proposé au public, emplacement, lieu libre, description publique, consignes, compétences] */
    private const array POSTS = [
        'welcome' => ['reception', 'Accueil du public', true, 'hall', null, 'Accueillir, orienter, distribuer les programmes.', 'Gilet et talkie à retirer au bureau de l\'organisation.', 'À l\'aise avec le public'],
        'room' => ['reception', 'Contrôle des salles', false, 'grace', null, null, 'Compter les entrées ; au-delà de la jauge, prévenir le bureau.', null],
        'setup' => ['logistics', 'Montage', false, null, 'Quai de déchargement', null, 'Chaussures fermées obligatoires.', 'Porter des charges'],
        'bar' => [null, 'Buvette', true, null, 'Cour intérieure', 'Servir boissons et repas.', 'Caisse à compter à chaque relève.', null],
    ];

    /** code => [poste, début, fin, minimum, maximum, libre-service, séance liée, bénévoles affectés] */
    private const array SHIFTS = [
        'setup-1' => ['setup', '+29 days 18:00', '+29 days 22:00', 2, null, false, null, ['nour', 'sacha']],
        'welcome-1' => ['welcome', '+30 days 09:30', '+30 days 14:00', 2, 4, false, null, ['BE', 'camille']],
        'welcome-2' => ['welcome', '+30 days 14:00', '+30 days 18:00', 2, 3, true, null, ['dominique']],
        'bar-1' => ['bar', '+30 days 12:00', '+30 days 16:00', 1, 1, false, null, ['nour']],
        'welcome-3' => ['welcome', '+31 days 10:00', '+31 days 14:00', 1, 3, true, null, ['dominique']],
        'bar-2' => ['bar', '+31 days 12:00', '+31 days 16:00', 1, null, true, null, ['camille', 'sacha']],
        'room-concert' => ['room', '+31 days 20:00', '+31 days 23:00', 1, 2, false, 'concert', ['BE']],
    ];

    /** code => [besoin, effectif, état] */
    public const array COVERAGE = [
        'setup-1' => [2, 2, 'sufficient'],
        'welcome-1' => [2, 2, 'sufficient'],
        'welcome-2' => [2, 1, 'understaffed'],
        'bar-1' => [1, 1, 'full'],
        'welcome-3' => [1, 1, 'sufficient'],
        'bar-2' => [1, 2, 'sufficient'],
        'room-concert' => [1, 1, 'sufficient'],
    ];

    /** code => [nom, état, compétences, message] ; toutes sans compte */
    private const array PEOPLE = [
        'camille' => ['Camille Martin', VolunteerStatus::Accepted, 'Service, caisse', 'Déjà bénévole l\'an dernier.'],
        'dominique' => ['Dominique Petit', VolunteerStatus::Accepted, 'Anglais, langue des signes', null],
        'nour' => ['Nour Benali', VolunteerStatus::Accepted, 'Montage de scènes', null],
        'sacha' => ['Sacha Leroy', VolunteerStatus::Accepted, null, null],
        'eli' => ['Éli Moreau', VolunteerStatus::Pending, 'Premiers secours', 'Je viens en train, disponible à partir de 11 h.'],
        'charlie' => ['Charlie Durand', VolunteerStatus::Declined, null, 'Disponible une heure le dimanche.'],
        'alex' => ['Alex Girard', VolunteerStatus::PendingConfirmation, null, null],
    ];

    public function __construct(private readonly ReferenceDate $referenceDate)
    {
    }

    public static function shift(string $code): string
    {
        return 'volunteer-shift-'.$code;
    }

    public static function post(string $code): string
    {
        return 'volunteer-post-'.$code;
    }

    /** `BE`, ou un code de `PEOPLE`. */
    public static function volunteer(string $code): string
    {
        return 'volunteer-'.$code;
    }

    public function getDependencies(): array
    {
        return [ScheduleFixtures::class];
    }

    public function load(ObjectManager $manager): void
    {
        $event = $this->getReference(EventFixtures::MAIN, Event::class);
        $eventManager = $this->getReference(AccountFixtures::ref('GE'), User::class);

        foreach (['reception' => ['Accueil', '#1f77b4', 'Le premier visage du festival.'], 'logistics' => ['Logistique', '#2ca02c', 'Montage, démontage, matériel.']] as $code => [$name, $color, $description]) {
            $team = new VolunteerTeam($event, $name, $color);
            $team->description = $description;
            $team->position = 'reception' === $code ? 0 : 1;
            $manager->persist($team);
            $this->addReference('volunteer-team-'.$code, $team);
        }
        $manager->persist(new TeamLead($this->getReference('volunteer-team-reception', VolunteerTeam::class), $this->getReference(AccountFixtures::ref('RE'), User::class), $this->at('-30 days 10:00')));

        foreach (self::POSTS as $code => [$team, $name, $public, $location, $freeLocation, $description, $instructions, $skills]) {
            $post = new VolunteerPost($event, $name);
            $post->team = null === $team ? null : $this->getReference('volunteer-team-'.$team, VolunteerTeam::class);
            $post->public = $public;
            $post->location = null === $location ? null : $this->getReference(VenueFixtures::location($location), Location::class);
            $post->freeLocation = $freeLocation;
            $post->publicDescription = $description;
            $post->instructions = $instructions;
            $post->desiredSkills = $skills;
            $post->position = 'room' === $code ? 1 : 0;
            $manager->persist($post);
            $this->addReference(self::post($code), $post);
        }

        $this->account($manager, $event);
        foreach (self::PEOPLE as $code => [$name, $status, $skills, $message]) {
            $this->person($manager, $event, $code, $name, $status, $skills, $message);
        }

        foreach (self::SHIFTS as $code => [$post, $from, $to, $minimum, $maximum, $selfService, $session, $assigned]) {
            $shift = new VolunteerShift($this->getReference(self::post($post), VolunteerPost::class), $event, $this->at($from), $this->at($to));
            $shift->minVolunteers = $minimum;
            $shift->maxVolunteers = $maximum;
            $shift->selfService = $selfService;
            $shift->session = null === $session ? null : $this->getReference(ScheduleFixtures::session($session), Session::class);
            $manager->persist($shift);
            $this->addReference(self::shift($code), $shift);
            foreach ($assigned as $person) {
                $assignment = new ShiftAssignment($shift, $this->getReference(self::volunteer($person), Volunteer::class), AssignmentOrigin::Manager, $this->at('-8 days 18:00'));
                $assignment->createdBy = $eventManager;
                $assignment->status = AssignmentStatus::Assigned;
                $manager->persist($assignment);
            }
        }

        // Souhaits : un créneau existant, une plage proposée, un souhait décliné.
        $this->wish($manager, $this->getReference(self::volunteer('BE'), Volunteer::class), $this->getReference(self::shift('welcome-3'), VolunteerShift::class), 'Je peux renforcer l\'accueil samedi matin.');
        $proposed = new ShiftWish($this->getReference(self::volunteer('eli'), Volunteer::class), $this->getReference(self::post('bar'), VolunteerPost::class), $this->at('+32 days 11:00'), $this->at('+32 days 14:00'), $this->at('-5 days 20:00'));
        $proposed->comment = 'Dimanche midi, si besoin.';
        $manager->persist($proposed);
        $declined = $this->wish($manager, $this->getReference(self::volunteer('charlie'), Volunteer::class), $this->getReference(self::shift('bar-2'), VolunteerShift::class), null);
        $declined->status = WishStatus::Declined;
        $declined->decidedAt = $this->at('-6 days 10:00');

        // L'animatrice demande un renfort pour sa seconde séance (PROP-11).
        $request = new VolunteerRequest($this->getReference(ScheduleFixtures::session('esteren-2'), Session::class), 1, $this->at('-2 days 21:00'));
        $request->requestedBy = $this->getReference(AccountFixtures::ref('AN'), User::class);
        $request->instructions = 'Quelqu\'un pour accueillir les retardataires pendant la première heure.';
        $manager->persist($request);

        $manager->flush();
    }

    private function account(ObjectManager $manager, Event $event): void
    {
        $user = $this->getReference(AccountFixtures::ref('BE'), User::class);
        $volunteer = $this->sheet($manager, $event, 'BE', $user->getDisplayName(), VolunteerStatus::Accepted, $user->getEmail());
        $volunteer->user = $user;
        $volunteer->skills = 'Accueil, permis B';
        $volunteer->message = 'Hâte d\'y être !';
        $volunteer->availabilityComment = 'Pas le dimanche.';
        $volunteer->internalNotes = 'Très à l\'aise avec le public.';
        foreach (['+30 days', '+31 days'] as $day) {
            $manager->persist(new VolunteerAvailability($volunteer, $this->at($day.' 08:00'), $this->at($day.' 23:30')));
        }
    }

    private function person(ObjectManager $manager, Event $event, string $code, string $name, VolunteerStatus $status, ?string $skills, ?string $message): void
    {
        $volunteer = $this->sheet($manager, $event, $code, $name, $status, $code.'@benevoles.invalid');
        $volunteer->skills = $skills;
        $volunteer->message = $message;
        $volunteer->phone = '+33 1 99 00 00 0'.array_search($code, array_keys(self::PEOPLE), true);
        if (VolunteerStatus::PendingConfirmation === $status) {
            $volunteer->confirmBefore = $this->at('+6 days 12:00');
        }
    }

    private function sheet(ObjectManager $manager, Event $event, string $code, string $name, VolunteerStatus $status, string $email): Volunteer
    {
        $volunteer = new Volunteer($event, $name, $status, VolunteerOrigin::Public, 'fr', $this->at('-12 days 19:00'));
        $volunteer->emailCanonical = $email;
        $volunteer->decidedAt = \in_array($status, [VolunteerStatus::Accepted, VolunteerStatus::Declined], true) ? $this->at('-10 days 09:00') : null;
        $manager->persist($volunteer);
        $this->addReference(self::volunteer($code), $volunteer);

        return $volunteer;
    }

    private function wish(ObjectManager $manager, Volunteer $volunteer, VolunteerShift $shift, ?string $comment): ShiftWish
    {
        $wish = new ShiftWish($volunteer, $shift->post, $shift->startsAt, $shift->endsAt, $this->at('-7 days 20:00'));
        $wish->shift = $shift;
        $wish->comment = $comment;
        $manager->persist($wish);

        return $wish;
    }

    private function at(string $offset): \DateTimeImmutable
    {
        return $this->referenceDate->at($offset, EventFixtures::TIMEZONE);
    }
}
