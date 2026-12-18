<?php

declare(strict_types=1);

namespace App\Tests\Schedule;

use App\Entity\Activity;
use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Event;
use App\Entity\Session;
use App\Entity\ShiftAssignment;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Tests\Event\EventApiTestCase;
use App\Tests\Security\Matrix\Actor;

/**
 * Séances : réglages, ouverture des inscriptions, déplacement, annulation, créneaux bénévoles liés
 * (PROG-06 à PROG-09, PROG-R5, BENO-R2).
 */
final class SessionTest extends EventApiTestCase
{
    /**
     * @param array<string, mixed> $more
     */
    private function settings(string $session, array $more): void
    {
        $this->actor()->put('/api/sessions/'.$this->id($session).'/settings', $more + ['visible' => true, 'access' => 'registration', 'registrationsOpen' => true, 'version' => 1, 'capacity' => 12, 'maxGroupSize' => 4]);
    }

    public function testSettingsProtectTheAttendees(): void
    {
        $this->settings('sessionA', ['capacity' => 1]);
        self::assertConflict($this->api, 'capacity_below_taken');
        self::assertSame(2, $this->api->json()['seatsTaken']);

        $this->settings('sessionA', ['visible' => false]);
        self::assertConflict($this->api, 'confirmation_required');
        self::assertSame([1, 2], [$this->api->json()['registrationCount'], $this->api->json()['attendeeCount']]);
        $this->settings('sessionA', ['visible' => false, 'confirm' => true, 'capacity' => 2, 'attendeeMessage' => ' À l\'étage ']);
        self::assertStatus(200, $this->api);
        $session = $this->api->json();
        self::assertSame([false, 2, 2, 'À l\'étage', 2], [$session['visible'], $session['capacity'], $session['maxGroupSize'], $session['attendeeMessage'], $session['version']]);
        $this->api->anonymous()->get('/api/public/sessions/'.$this->id('sessionA'));
        self::assertStatus(404, $this->api);

        $this->settings('sessionA', ['version' => 1]);
        self::assertConflict($this->api, 'stale_object');
        // Jauge vide = illimitée ; l'entrée libre n'a pas d'inscriptions ouvertes.
        $this->settings('sessionA', ['version' => 2, 'capacity' => null, 'access' => 'free']);
        self::assertStatus(200, $this->api);
        self::assertArrayNotHasKey('capacity', $this->api->json());
        self::assertFalse($this->api->json()['registrationsOpen']);

        // Une séance annulée ne rouvre jamais ses inscriptions.
        $this->settings('sessionCancelledA', []);
        self::assertStatus(200, $this->api);
        self::assertFalse($this->api->json()['registrationsOpen']);
    }

    public function testRegistrationsAreOpenedByManagersAndValidatedHosts(): void
    {
        $uri = '/api/sessions/'.$this->id('sessionClosedA');
        $this->actor(Actor::AN)->post($uri.'/open-registrations', ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertTrue($this->api->json()['registrationsOpen']);
        $this->actor(Actor::CO_HOST)->post($uri.'/close-registrations', ['version' => 2]);
        self::assertStatus(200, $this->api);
        foreach ([Actor::AN_OTHER, Actor::CO_HOST_PENDING, Actor::PA_OWNER] as $actor) {
            $this->actor($actor)->post($uri.'/open-registrations', ['version' => 3]);
            self::assertStatus(404, $this->api, $actor);
        }
        $this->actor()->post('/api/sessions/'.$this->id('sessionCancelledA').'/open-registrations', ['version' => 1]);
        self::assertConflict($this->api, 'invalid_state');

        // PROG-06, SEC-07 : la sélection ignore les séances d'un autre évènement, annulées ou déjà ouvertes.
        $this->actor()->post('/api/events/'.$this->id('eventA').'/sessions/open-registrations', ['sessionIds' => [$this->id('sessionClosedA'), $this->id('sessionA'), $this->id('sessionCancelledA'), $this->id('sessionUnscheduledA'), $this->id('sessionB')]]);
        self::assertStatus(200, $this->api);
        self::assertSame(1, array_sum(array_filter($this->api->json(), is_int(...))));
        self::assertSame('f', $this->api->dbString("SELECT CASE WHEN registrations_open THEN 't' ELSE 'f' END FROM session WHERE id = :id", ['id' => $this->id('sessionUnscheduledA')]));
    }

    public function testASessionMovesToAnEmptySlotWithItsAttendees(): void
    {
        $uri = '/api/sessions/'.$this->id('sessionA');
        $this->actor()->get($uri.'/impact');
        self::assertSame([1, 2, []], [$this->api->json()['registrationCount'], $this->api->json()['attendeeCount'], $this->api->json()['linkedShifts']]);

        $this->actor()->post($uri.'/move', ['timeSlotId' => $this->id('timeSlotClosedA'), 'version' => 1]);
        self::assertConflict($this->api, 'slot_filled');
        // SEC-07 : créneau d'un autre évènement ou inconnu, même réponse.
        foreach ([$this->id('timeSlotEmptyB'), $this->id('timeSlotUnscheduledA'), '018f0000-0000-7000-8000-000000000000'] as $slot) {
            $this->actor()->post($uri.'/move', ['timeSlotId' => $slot, 'version' => 1]);
            self::assertViolation($this->api, 'timeSlotId', 'time_slot.unknown');
        }
        $this->actor()->post($uri.'/move', ['timeSlotId' => $this->id('timeSlotEmptyA'), 'version' => 9]);
        self::assertConflict($this->api, 'stale_object');

        // Vers son propre créneau : rien ne change et personne n'est dérangé.
        $this->actor()->post($uri.'/move', ['timeSlotId' => $this->id('timeSlotA'), 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame(1, $this->api->json()['version']);
        self::assertSame([], $this->emails());

        $this->actor()->post($uri.'/move', ['timeSlotId' => $this->id('timeSlotEmptyA'), 'version' => 1]);
        self::assertStatus(200, $this->api);
        $session = $this->api->json();
        self::assertSame([$this->at('+6 hours'), $this->at('+7 hours'), $this->id('timeSlotEmptyA'), 2], [$session['startsAt'], $session['endsAt'], $session['timeSlotId'], $session['seatsTaken']]);
        $recipients = array_map(static fn ($mail): string => $mail->getTo()[0]->getAddress(), $this->emails());
        self::assertContains($this->user(Actor::AN)->getEmail(), $recipients);
        self::assertContains($this->user(Actor::CO_HOST)->getEmail(), $recipients);
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM time_slot WHERE id = :id', ['id' => $this->id('timeSlotA')]), 'L\'ancien créneau reste, vide.');
    }

    public function testAStartedOrCancelledSessionDoesNotMove(): void
    {
        $this->actor()->post('/api/sessions/'.$this->id('sessionPastA').'/cancel', ['version' => 1]);
        self::assertConflict($this->api, 'session_started');
        $this->actor()->post('/api/sessions/'.$this->id('sessionCancelledA').'/move', ['timeSlotId' => $this->id('timeSlotEmptyA'), 'version' => 1]);
        self::assertConflict($this->api, 'invalid_state');
        $this->actor()->post('/api/sessions/'.$this->id('sessionCancelledA').'/cancel', ['version' => 1]);
        self::assertConflict($this->api, 'invalid_state');
    }

    public function testCancellingFreesTheSlotAndKeepsTheTrace(): void
    {
        $uri = '/api/sessions/'.$this->id('sessionA');
        $shift = $this->shift('+1 hour', '+2 hours', 'sessionA');
        $this->actor()->post($uri.'/cancel', ['version' => 1, 'reason' => 'Animateur malade']);
        self::assertStatus(200, $this->api);
        $session = $this->api->json();
        self::assertSame(['cancelled', 'Animateur malade', $this->at('+2 hours'), $this->id('locationRoomA'), false], [$session['status'], $session['cancellationReason'], $session['startsAt'], $session['locationId'], $session['registrationsOpen']]);
        self::assertArrayNotHasKey('timeSlotId', $session);
        self::assertSame('cancelled_by_organizer', $this->api->dbString('SELECT status FROM registration WHERE id = :id', ['id' => $this->id('registrationA')]));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(session_id) FROM volunteer_shift WHERE id = :id', ['id' => $shift->id->toRfc4122()]), 'Le créneau bénévole reste, sans lien.');
        self::assertSame(['schedule.session.cancelled'], $this->auditActions('eventA'));

        // Affichée barrée au public, avec son motif.
        $this->api->anonymous()->get('/api/public/sessions/'.$this->id('sessionA'));
        self::assertSame(['cancelled', 'Animateur malade', false], [$this->api->json()['status'], $this->api->json()['cancellationReason'], $this->api->json()['registrationsOpen']]);

        // Le créneau vide se réutilise ; ou disparaît avec la séance si demandé.
        $this->actor()->post('/api/time-slots/'.$this->id('timeSlotA').'/place-organization-activity', ['activityId' => $this->id('organizationActivityA')]);
        self::assertStatus(201, $this->api);
        $this->actor()->post('/api/sessions/'.$this->id('sessionOtherA').'/cancel', ['version' => 1, 'deleteSlot' => true]);
        self::assertStatus(200, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM time_slot WHERE id = :id', ['id' => $this->id('timeSlotOtherA')]));
    }

    private function shift(string $from, string $to, ?string $session = null, string $post = 'Accueil'): VolunteerShift
    {
        $em = $this->api->em();
        $event = $this->object('eventA', Event::class);
        $row = new VolunteerPost($event, $post);
        $shift = new VolunteerShift($row, $event, $event->startsAt->modify($from), $event->startsAt->modify($to));
        $shift->session = null === $session ? null : $this->object($session, Session::class);
        $em->persist($row);
        $em->persist($shift);
        $em->persist(new ShiftAssignment($shift, $this->object('volunteerA', Volunteer::class), AssignmentOrigin::Manager, $this->world->now()));
        $em->flush();

        return $shift;
    }

    public function testLinkedShiftsAreShiftedTogether(): void
    {
        // Deux créneaux du même bénévole, à la suite : montage 13 h–15 h, accueil 15 h–17 h.
        $first = $this->shift('+1 hour', '+3 hours', 'sessionA', 'Montage')->id->toRfc4122();
        $second = $this->shift('+3 hours', '+5 hours', 'sessionA', 'Accueil')->id->toRfc4122();
        $foreign = $this->shift('+20 hours', '+21 hours', null, 'Vestiaire')->id->toRfc4122();
        $uri = '/api/sessions/'.$this->id('sessionA').'/move';
        $body = ['timeSlotId' => $this->id('timeSlotEmptyA'), 'version' => 1];
        $shifted = static fn (string ...$ids): array => ['linkedShifts' => array_map(static fn (string $id): array => ['shiftId' => $id, 'action' => 'shift'], array_values($ids))];

        // Un créneau non lié à cette séance, ou cité deux fois.
        $this->actor()->post($uri, $body + $shifted($foreign));
        self::assertViolation($this->api, 'linkedShifts[0].shiftId', 'shift.unknown');
        $this->actor()->post($uri, $body + ['linkedShifts' => [['shiftId' => $first, 'action' => 'shift'], ['shiftId' => $first, 'action' => 'keep']]]);
        self::assertViolation($this->api, 'linkedShifts[1].shiftId', 'shift.duplicate');

        // Décaler le premier seul (+4 h : 17 h–19 h) ne recoupe pas le second (15 h–17 h) ; mais décaler
        // de 4 h celui de 15 h en gardant un créneau à 19 h le recouperait.
        $blocking = $this->shift('+8 hours', '+10 hours', null, 'Bar')->id->toRfc4122();
        $this->actor()->post($uri, $body + $shifted($first, $second));
        self::assertConflict($this->api, 'assignment_overlap');
        self::assertSame([['shiftId' => $second, 'postName' => 'Accueil']], $this->api->json()['shifts']);
        self::assertSame(1, $this->api->dbInt('SELECT version FROM session WHERE id = :id', ['id' => $this->id('sessionA')]), 'Rien n\'est écrit.');
        $this->api->em()->getConnection()->executeStatement('DELETE FROM shift_assignment WHERE shift_id = :id', ['id' => $blocking]);

        // Ensemble, ils gardent leur écart : ni faux conflit, ni conflit manqué.
        $this->actor()->post($uri, $body + $shifted($first, $second));
        self::assertStatus(200, $this->api);
        $this->actor()->get('/api/sessions/'.$this->id('sessionA').'/impact');
        $linked = self::rows($this->api->json()['linkedShifts']);
        self::assertEqualsCanonicalizing([[$first, $this->at('+5 hours'), 1], [$second, $this->at('+7 hours'), 1]], array_map(static fn (array $s): array => [$s['shiftId'], $s['startsAt'], $s['assignedCount']], $linked));
    }

    public function testHostsReadTheirSessionsOnly(): void
    {
        $this->actor(Actor::AN)->get('/api/me/sessions');
        self::assertSame([$this->id('sessionA'), $this->id('sessionClosedA')], array_column($this->api->members(), 'id'));
        self::assertSame(['Sonorisation', 'Une grande table', true], [$this->api->members()[0]['slotEquipment'], $this->api->members()[0]['requiredEquipment'], $this->api->members()[0]['canManageAttendees']]);
        foreach ([Actor::CO_HOST_PENDING, Actor::GE, Actor::PA_OWNER] as $actor) {
            $this->actor($actor)->get('/api/me/sessions');
            self::assertSame([], $this->api->members(), $actor);
        }
        $this->actor(Actor::AN)->get('/api/sessions/'.$this->id('sessionOtherA').'/host-view');
        self::assertStatus(404, $this->api);

        $this->actor(Actor::AN)->get('/api/me/schedule');
        self::assertSame(['host', 'host'], array_map(static fn (array $i): string => str_contains(self::str($i['kind']), 'host') ? 'host' : self::str($i['kind']), $this->api->members()));
        $this->actor(Actor::AN)->get('/api/me/schedule?eventId='.$this->id('eventB'));
        self::assertSame([], $this->api->members());
    }

    public function testTheFrozenCopyDoesNotFollowTheActivityOfAHost(): void
    {
        // PROG-R6 : modifier l'activité d'un animateur ne change pas le programme publié.
        $activity = $this->object('activityA', Activity::class);
        $activity->name = 'Nouveau titre jamais validé';
        $activity->description = '<p>Publicité</p>';
        $this->api->em()->flush();

        $this->api->anonymous()->get('/api/public/sessions/'.$this->id('sessionA'));
        self::assertSame(['Les Ombres d\'Esteren', '<p>Les Ombres d\'Esteren</p>'], [$this->api->json()['title'], $this->api->json()['description']]);
    }
}
