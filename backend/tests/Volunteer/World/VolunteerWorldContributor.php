<?php

declare(strict_types=1);

namespace App\Tests\Volunteer\World;

use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\RequestStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Enum\WishStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\SignedLink;
use App\Entity\TeamLead;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerRequest;
use App\Entity\VolunteerShift;
use App\Entity\VolunteerTeam;
use App\Security\Token\OpaqueToken;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\World\MatrixWorld;
use App\Tests\Security\World\WorldContributor;

/**
 * Monde de référence du bénévolat (chantier C4), aux noms de
 * `tests/Security/matrix-drafts/WORLD-NEEDS-b.md`. Les candidatures minimales de C3a sont complétées
 * en SQL, pour que chaque objet garde la version 1.
 *
 * Jour 1 de `eventA`, en heures après l'ouverture (H) :
 * `shiftA` H+2…4 (séance A) · `shiftSelfA` H+5…6 · `shiftWishA` H+6…7 · `shiftFreeA` H+7…8 ·
 * plage libre `freeStartsAt` H+8…9 · `shiftNoTeamA` H+9…10 · `shiftLinkA` H+10…11.
 */
final class VolunteerWorldContributor implements WorldContributor
{
    private const array RESOURCES = [
        'volunteer-team', 'volunteer-post', 'volunteer-shift', 'volunteer', 'volunteer-contact', 'shift-wish',
        'shift-assignment', 'volunteer-request', 'volunteering', 'volunteering-public',
    ];

    public function order(): int
    {
        return 60;
    }

    public function build(MatrixWorld $world): void
    {
        $em = $world->em();
        $now = $world->now();
        /** @var Event $eventA */
        $eventA = $world->get('eventA');
        /** @var Event $eventB */
        $eventB = $world->get('eventB');
        /** @var VolunteerTeam $teamA */
        $teamA = $world->get('teamA');
        /** @var VolunteerTeam $teamA2 */
        $teamA2 = $world->get('teamA2');
        /** @var VolunteerTeam $teamB */
        $teamB = $world->get('teamB');
        /** @var Session $sessionA */
        $sessionA = $world->get('sessionA');
        /** @var Session $sessionOther */
        $sessionOther = $world->get('sessionOtherA');
        /** @var Session $sessionB */
        $sessionB = $world->get('sessionB');
        /** @var Location $room */
        $room = $world->get('locationRoomA');
        /** @var Location $roomB */
        $roomB = $world->get('locationRoomB');
        $ge = $world->user(Actor::GE);
        $start = $eventA->startsAt;
        $startB = $eventB->startsAt;

        // ---- Équipes et responsables ----
        $teamEmpty = new VolunteerTeam($eventA, 'Équipe sans poste', '#9467bd');
        $teamEmpty->description = 'Équipe de montage';
        $em->persist($teamEmpty);
        self::name($world, 'teamEmptyA', $teamEmpty);
        foreach ([$teamA, $teamA2, $teamB] as $team) {
            $em->getConnection()->update('volunteer_team', ['description' => 'Équipe '.$team->name], ['id' => $team->id->toRfc4122()]);
            $em->refresh($team);
        }
        self::name($world, 'teamLeadA', $em->getRepository(TeamLead::class)->findOneBy(['team' => $teamA, 'user' => $world->user(Actor::RE)]));

        // ---- Postes ----
        $postA = $this->post($world, 'postA', $eventA, $teamA, 'Accueil du public', true, $room);
        $postA2 = $this->post($world, 'postA2', $eventA, $teamA2, 'Montage des scènes', false, $room);
        $this->post($world, 'postFreeA2', $eventA, $teamA2, 'Parking', false, null);
        $postNoTeam = $this->post($world, 'postNoTeamA', $eventA, null, 'Buvette', true, null);
        $this->post($world, 'postEmptyA', $eventA, $teamA, 'Vestiaire', false, null);
        $postB = $this->post($world, 'postB', $eventB, $teamB, 'Accueil B', true, $roomB);

        // ---- Créneaux ----
        $shiftA = $this->shift($world, 'shiftA', $postA, $start->modify('+2 hours'), 2, 1, 4, false, $sessionA);
        $this->shift($world, 'shiftSelfA', $postA, $start->modify('+5 hours'), 1, 1, 4, true);
        $shiftWish = $this->shift($world, 'shiftWishA', $postA, $start->modify('+6 hours'), 1, 1, 4, false);
        $this->shift($world, 'shiftFreeA', $postA, $start->modify('+7 hours'), 1, 1, 4, false);
        $shiftNoTeam = $this->shift($world, 'shiftNoTeamA', $postNoTeam, $start->modify('+9 hours'), 1, 1, null, false);
        $shiftLink = $this->shift($world, 'shiftLinkA', $postA, $start->modify('+10 hours'), 1, 1, 4, false);
        $shiftPast = $this->shift($world, 'shiftPastA', $postNoTeam, $now->modify('-3 days'), 2, 1, 4, false);
        $shiftA2 = $this->shift($world, 'shiftA2', $postA2, $start->modify('+2 hours'), 2, 3, 6, false, $sessionOther);
        $shiftB = $this->shift($world, 'shiftB', $postB, $startB->modify('+2 hours'), 2, 1, 4, false, $sessionB);
        $shiftPastB = $this->shift($world, 'shiftPastB', $postB, $now->modify('-3 days'), 2, 1, 4, false);
        $this->shift($world, 'shiftSelfB', $postB, $startB->modify('+5 hours'), 1, 1, 4, true);

        // ---- Candidatures ----
        $volunteerA = $this->complete($world, 'volunteerA');
        $unassigned = $this->complete($world, 'volunteerUnassignedA');
        $this->complete($world, 'volunteerPendingA');
        $this->complete($world, 'volunteerDeclinedA');
        $volunteerB = $this->complete($world, 'volunteerB');
        $ofRe = $this->sheet($world, 'volunteerOfReA', $eventA, 'Bénévole responsable', VolunteerStatus::Accepted, 'unused@matrix.test', $world->user(Actor::RE_VOLUNTEER));
        $ofTeamA2 = $this->sheet($world, 'volunteerOfTeamA2', $eventA, 'Bénévole au montage', VolunteerStatus::Accepted, 'montage@matrix.test');
        $link = $this->sheet($world, 'volunteerLinkA', $eventA, 'Bénévole sans compte', VolunteerStatus::Accepted, 'volunteer-link@matrix.test');
        $unconfirmed = $this->sheet($world, 'volunteerUnconfirmedA', $eventA, 'Bénévole à confirmer', VolunteerStatus::PendingConfirmation, 'volunteer-unconfirmed@matrix.test');
        $unconfirmed->confirmBefore = $now->modify('+7 days');
        $unconfirmed->internalNotes = null;
        $expired = $this->sheet($world, 'volunteerUnconfirmedExpiredA', $eventA, 'Bénévole jamais confirmé', VolunteerStatus::PendingConfirmation, 'volunteer-expired@matrix.test');
        $expired->confirmBefore = $now->modify('-1 day');
        $manual = new Volunteer($eventA, 'Bénévole saisi à la main', VolunteerStatus::Accepted, VolunteerOrigin::Manager, 'fr', $now);
        $manual->emailCanonical = 'user@matrix.test';
        $manual->phone = '+33 6 00 00 00 09';
        $manual->skills = 'Cuisine';
        $manual->decidedAt = $now;
        $em->persist($manual);
        self::name($world, 'volunteerManualA', $manual);
        $linkB = $this->sheet($world, 'volunteerLinkB', $eventB, 'Bénévole sans compte B', VolunteerStatus::Accepted, 'volunteer-link@matrix.test');

        // ---- Souhaits ----
        $this->wish($world, 'wishMineA', $volunteerA, $postA, $start->modify('+8 hours'));
        $this->wish($world, 'wishAcceptedMineA', $volunteerA, $postNoTeam, $shiftNoTeam->startsAt, $shiftNoTeam, WishStatus::Accepted);
        $this->wish($world, 'wishA', $unassigned, $postA, $shiftWish->startsAt, $shiftWish);
        $this->wish($world, 'wishA2', $ofTeamA2, $postA2, $shiftA2->startsAt, $shiftA2);
        $this->wish($world, 'wishLinkA', $link, $postA, $shiftWish->startsAt, $shiftWish);
        $this->wish($world, 'wishUnconfirmedA', $unconfirmed, $postA, $shiftWish->startsAt, $shiftWish);
        $this->wish($world, 'wishB', $volunteerB, $postB, $startB->modify('+8 hours'));
        $this->wish($world, 'wishAcceptedMineB', $volunteerB, $postB, $shiftB->startsAt, $shiftB, WishStatus::Accepted);
        $this->wish($world, 'wishLinkB', $linkB, $postB, $startB->modify('+8 hours'));

        // ---- Affectations ----
        $this->assignment($world, 'assignmentA', $shiftA, $volunteerA, $ge);
        $this->assignment($world, 'assignmentPastA', $shiftPast, $volunteerA, $ge, done: true);
        $this->assignment($world, 'assignmentDoneA', $shiftA, $ofRe, $ge, done: true);
        $this->assignment($world, 'assignmentLinkA', $shiftLink, $link, $ge);
        $this->assignment($world, 'assignmentA2', $shiftA2, $ofTeamA2, $ge, done: true);
        $this->assignment($world, 'assignmentB', $shiftB, $volunteerB, $world->user(Actor::GE_OTHER_VENUE));
        $this->assignment($world, 'assignmentPastB', $shiftPastB, $volunteerB, $world->user(Actor::GE_OTHER_VENUE), done: true);
        $this->assignment($world, 'assignmentLinkB', $shiftB, $linkB, $world->user(Actor::GE_OTHER_VENUE));

        // ---- Demandes de l'animateur ----
        $this->request($world, 'volunteerRequestA', $sessionA, RequestStatus::Open);
        $this->request($world, 'volunteerRequestOldA', $sessionA, RequestStatus::Declined)->decisionMessage = 'Plus personne de libre';
        $this->request($world, 'volunteerRequestDoneA', $sessionA, RequestStatus::Accepted)->shift = $shiftA;
        $this->request($world, 'volunteerRequestB', $sessionB, RequestStatus::Open);

        // ---- Valeurs ----
        foreach (['freeStartsAt' => $start->modify('+8 hours'), 'freeEndsAt' => $start->modify('+9 hours'), 'availStartsAt' => $start, 'availEndsAt' => $start->modify('+12 hours'), 'shiftAStartsAt' => $shiftA->startsAt, 'shiftAEndsAt' => $shiftA->endsAt] as $name => $instant) {
            self::name($world, $name, $instant->format(\DATE_ATOM));
        }

        // ---- Liens signés ----
        $this->link($world, 'volunteerManageToken', $link, SignedLinkPurpose::Manage, $eventA->endsAt);
        $this->link($world, 'volunteerExpiredToken', $link, SignedLinkPurpose::Manage, $now->modify('-1 hour'));
        $this->link($world, 'volunteerRevokedToken', $link, SignedLinkPurpose::Manage, $eventA->endsAt, revoked: true);
        $this->link($world, 'volunteerConfirmToken', $unconfirmed, SignedLinkPurpose::Confirm, $now->modify('+7 days'));
        $this->link($world, 'volunteerConfirmExpiredToken', $expired, SignedLinkPurpose::Confirm, $now->modify('-1 day'));
        $this->link($world, 'volunteerManualToken', $manual, SignedLinkPurpose::Manage, $eventA->endsAt);
        $this->link($world, 'volunteerLinkTokenB', $linkB, SignedLinkPurpose::Manage, $eventB->endsAt);
        self::name($world, 'unknownLinkToken', OpaqueToken::generate());
        if (!$world->has('registrationManageToken')) {
            $registration = new Registration($sessionA, 'Participant sans compte', 1, RegistrationStatus::Confirmed, RegistrationOrigin::Public, 'fr', $now);
            $registration->emailCanonical = 'registration-link@matrix.test';
            $em->persist($registration);
            $this->link($world, 'registrationManageToken', $registration, SignedLinkPurpose::Manage, $eventA->endsAt);
        }
        $em->flush();
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        if (!\in_array($resource, self::RESOURCES, true)) {
            return false;
        }
        $em = $world->em();
        $em->flush();
        $connection = $em->getConnection();
        $set = static fn (string $table, string $object, array $values): int => self::update($world, $table, $object, $values);
        $now = $world->now();

        $volunteerA = static function (VolunteerStatus $status, ?AssignmentStatus $assignment, ?WishStatus $wish = null) use ($set): int {
            $set('volunteer', 'volunteerA', ['status' => $status->value]);
            if (null !== $wish) {
                $set('shift_wish', 'wishMineA', ['status' => $wish->value]);
                $set('shift_wish', 'wishAcceptedMineA', ['status' => $wish->value]);
            }

            return null === $assignment ? 1 : $set('shift_assignment', 'assignmentA', ['status' => $assignment->value]);
        };
        /** @param array<string, string> $assignment */
        $running = static function (array $assignment) use ($set, $now): int {
            $times = ['starts_at' => self::sql($now->modify('-1 hour')), 'ends_at' => self::sql($now->modify('+1 hour'))];
            $set('volunteer_shift', 'shiftA', $times);
            $set('session', 'sessionA', $times);

            return [] === $assignment ? 1 : $set('shift_assignment', 'assignmentA', $assignment);
        };
        $arrived = self::sql($now->modify('-1 hour'));

        $handled = match ($state) {
            'event_archived' => $set('event', 'eventA', ['status' => EventStatus::Archived->value]),
            'event_draft' => $set('event', 'eventA', ['status' => EventStatus::Draft->value]),
            'applications_closed' => $set('event', 'eventA', ['volunteer_applications_deadline' => self::sql($now->modify('-1 hour'))]),
            'no_team_link' => $connection->delete('shift_wish', ['id' => $world->scalar('wishMineA')]),
            'volunteer_not_accepted' => $set('volunteer', 'volunteerUnassignedA', ['status' => VolunteerStatus::Pending->value]),
            'decided' => 'shift-wish' === $resource
                ? $set('shift_wish', 'wishA', ['status' => WishStatus::Declined->value, 'decided_at' => self::sql($now)])
                : $set('volunteer_request', 'volunteerRequestA', ['status' => RequestStatus::Declined->value, 'decided_at' => self::sql($now)]),
            'pending' => $volunteerA(VolunteerStatus::Pending, AssignmentStatus::Removed),
            'declined' => $volunteerA(VolunteerStatus::Declined, AssignmentStatus::Removed),
            'withdrawn' => $volunteerA(VolunteerStatus::Withdrawn, AssignmentStatus::Resigned, WishStatus::Withdrawn),
            'checked_in' => $set('shift_assignment', 'assignmentA', ['status' => AssignmentStatus::Present->value, 'arrived_at' => $arrived]),
            'in_progress' => $running([]),
            'present' => $running(['status' => AssignmentStatus::Present->value, 'arrived_at' => $arrived]),
            'done' => $running(['status' => AssignmentStatus::Done->value, 'arrived_at' => $arrived, 'left_at' => self::sql($now)]),
            'absent' => $running(['status' => AssignmentStatus::Absent->value]),
            'removed' => $set('shift_assignment', 'assignmentA', ['status' => AssignmentStatus::Removed->value]),
            default => null,
        };
        if (null === $handled) {
            return false;
        }
        $em->clear();

        return true;
    }

    /** Un nom partagé (jeton, plage libre) peut déjà être fourni par un autre chantier. */
    private static function name(MatrixWorld $world, string $name, mixed $value): void
    {
        if (!$world->has($name)) {
            $world->set($name, $value);
        }
    }

    /**
     * @param array<mixed> $values
     */
    private static function update(MatrixWorld $world, string $table, string $object, array $values): int
    {
        $row = [];
        foreach ($values as $column => $value) {
            $row[(string) $column] = $value;
        }

        return (int) $world->em()->getConnection()->update($table, $row, ['id' => $world->scalar($object)]);
    }

    private static function sql(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }

    private function post(MatrixWorld $world, string $name, Event $event, ?VolunteerTeam $team, string $label, bool $public, ?Location $location): VolunteerPost
    {
        $post = new VolunteerPost($event, $label);
        $post->team = $team;
        $post->public = $public;
        $post->location = $location;
        $post->freeLocation = null === $location ? 'Sous le chapiteau' : null;
        $post->publicDescription = 'Description publique de '.$label;
        $post->instructions = 'Consignes de '.$label;
        $post->desiredSkills = 'Bonne humeur';
        $world->em()->persist($post);
        self::name($world, $name, $post);

        return $post;
    }

    private function shift(MatrixWorld $world, string $name, VolunteerPost $post, \DateTimeImmutable $startsAt, int $hours, int $minimum, ?int $maximum, bool $selfService, ?Session $session = null): VolunteerShift
    {
        $shift = new VolunteerShift($post, $post->event, $startsAt, $startsAt->modify(\sprintf('+%d hours', $hours)));
        $shift->minVolunteers = $minimum;
        $shift->maxVolunteers = $maximum;
        $shift->selfService = $selfService;
        $shift->session = $session;
        $world->em()->persist($shift);
        self::name($world, $name, $shift);

        return $shift;
    }

    /** Complète une candidature créée par C3a, sans changer sa version. */
    private function complete(MatrixWorld $world, string $name): Volunteer
    {
        /** @var Volunteer $volunteer */
        $volunteer = $world->get($name);
        $em = $world->em();
        $em->flush();
        $em->getConnection()->update('volunteer', [
            'email_canonical' => $volunteer->user?->getEmail(),
            'phone' => '+33 6 00 00 00 00',
            'skills' => 'Accueil, premiers secours',
            'message' => 'Heureuse de revenir',
            'availability_comment' => 'Pas après minuit',
            'internal_notes' => VolunteerStatus::Pending === $volunteer->status ? null : 'Note interne de '.$name,
        ], ['id' => $volunteer->id->toRfc4122()]);
        $em->refresh($volunteer);
        $em->persist(new VolunteerAvailability($volunteer, $volunteer->event->startsAt, $volunteer->event->startsAt->modify('+12 hours')));

        return $volunteer;
    }

    private function sheet(MatrixWorld $world, string $name, Event $event, string $label, VolunteerStatus $status, string $email, ?User $user = null): Volunteer
    {
        $volunteer = new Volunteer($event, $label, $status, VolunteerOrigin::Public, 'fr', $world->now());
        $volunteer->user = $user;
        $volunteer->emailCanonical = $user?->getEmail() ?? $email;
        $volunteer->phone = '+33 6 00 00 00 00';
        $volunteer->skills = 'Accueil';
        $volunteer->message = 'Disponible';
        $volunteer->availabilityComment = 'Pas après minuit';
        $volunteer->internalNotes = 'Note interne de '.$name;
        $volunteer->decidedAt = VolunteerStatus::Accepted === $status ? $world->now() : null;
        $world->em()->persist($volunteer);
        $world->em()->persist(new VolunteerAvailability($volunteer, $event->startsAt, $event->startsAt->modify('+12 hours')));
        self::name($world, $name, $volunteer);

        return $volunteer;
    }

    private function wish(MatrixWorld $world, string $name, Volunteer $volunteer, VolunteerPost $post, \DateTimeImmutable $startsAt, ?VolunteerShift $shift = null, WishStatus $status = WishStatus::Pending): void
    {
        $wish = new ShiftWish($volunteer, $post, $startsAt, $shift->endsAt ?? $startsAt->modify('+1 hour'), $world->now());
        $wish->shift = $shift;
        $wish->comment = 'Avec plaisir';
        $wish->status = $status;
        $wish->decidedAt = WishStatus::Pending === $status ? null : $world->now();
        $world->em()->persist($wish);
        self::name($world, $name, $wish);
    }

    private function assignment(MatrixWorld $world, string $name, VolunteerShift $shift, Volunteer $volunteer, User $by, bool $done = false): void
    {
        $assignment = new ShiftAssignment($shift, $volunteer, AssignmentOrigin::Manager, $world->now());
        $assignment->createdBy = $by;
        if ($done) {
            $assignment->status = AssignmentStatus::Done;
            $assignment->arrivedAt = $shift->startsAt;
            $assignment->leftAt = $shift->endsAt;
        }
        $world->em()->persist($assignment);
        self::name($world, $name, $assignment);
    }

    private function request(MatrixWorld $world, string $name, Session $session, RequestStatus $status): VolunteerRequest
    {
        $request = new VolunteerRequest($session, 2, $world->now());
        $request->requestedBy = 'volunteerRequestB' === $name ? null : $world->user(Actor::AN);
        $request->instructions = 'Accueillir les joueurs';
        $request->status = $status;
        $request->decidedAt = RequestStatus::Open === $status ? null : $world->now();
        $world->em()->persist($request);
        self::name($world, $name, $request);

        return $request;
    }

    private function link(MatrixWorld $world, string $name, Volunteer|Registration $object, SignedLinkPurpose $purpose, \DateTimeImmutable $expiresAt, bool $revoked = false): void
    {
        $token = OpaqueToken::generate();
        $link = new SignedLink(OpaqueToken::hash($token), $purpose, $expiresAt, $world->now());
        if ($object instanceof Volunteer) {
            $link->volunteer = $object;
        } else {
            $link->registration = $object;
        }
        $link->revokedAt = $revoked ? $world->now() : null;
        $world->em()->persist($link);
        self::name($world, $name, $token);
    }
}
