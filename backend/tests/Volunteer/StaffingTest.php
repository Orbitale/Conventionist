<?php

declare(strict_types=1);

namespace App\Tests\Volunteer;

use App\Tests\Security\Matrix\Actor;

/**
 * Souhaits, affectations, pointage et demandes de l'animateur (BENO-06, BENO-07, BENO-10, BENO-11,
 * PROP-11).
 */
final class StaffingTest extends VolunteerApiTestCase
{
    /**
     * @param array<string, mixed> $body
     */
    private function accept(string $wish, array $body): void
    {
        $this->actor()->post('/api/shift-wishes/'.$this->id($wish).'/accept', $body);
    }

    public function testAcceptOnTheWishedShift(): void
    {
        $this->accept('wishA', ['mode' => 'assign']);
        self::assertStatus(200, $this->api);
        self::assertSame($this->id('shiftWishA'), $this->api->json()['shiftId']);
        self::assertSame('accepted', $this->column('shift_wish', 'status', 'wishA'));
        $assignment = self::str($this->api->json()['id']);
        $this->accept('wishA', ['mode' => 'assign']);
        self::assertConflict($this->api, 'invalid_state');

        // BENO-R5 : retirer l'affectation remet le souhait à traiter.
        $this->actor()->post('/api/shift-assignments/'.$assignment.'/remove', ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame('pending', $this->column('shift_wish', 'status', 'wishA'));
    }

    public function testAcceptAProposedRangeCreatesAShift(): void
    {
        $this->accept('wishMineA', ['mode' => 'assign']);
        self::assertViolation($this->api, 'mode', 'wish.no_shift');
        $this->accept('wishMineA', ['mode' => 'create_shift']);
        self::assertStatus(200, $this->api);
        self::assertSame($this->at('+8 hours'), $this->api->json()['startsAt']);
        $id = self::str($this->api->json()['shiftId']);
        self::assertSame(1, $this->api->dbInt('SELECT min_volunteers FROM volunteer_shift WHERE id = :id', ['id' => $id]));
    }

    public function testAcceptByAdjustingOrChoosingAnotherShift(): void
    {
        $this->accept('wishMineA', ['mode' => 'adjust_shift', 'shiftId' => $this->id('shiftNoTeamA')]);
        self::assertViolation($this->api, 'shiftId', 'shift.unknown');
        $this->accept('wishMineA', ['mode' => 'assign_other', 'shiftId' => $this->id('shiftB')]);
        self::assertViolation($this->api, 'shiftId', 'shift.unknown');
        $this->accept('wishMineA', ['mode' => 'assign_other']);
        self::assertViolation($this->api, 'shiftId', 'shift.required');
        $this->actor(Actor::RE)->post('/api/shift-wishes/'.$this->id('wishMineA').'/accept', ['mode' => 'assign_other', 'shiftId' => $this->id('shiftA2')]);
        self::assertViolation($this->api, 'shiftId', 'shift.unknown');

        $this->accept('wishMineA', ['mode' => 'adjust_shift', 'shiftId' => $this->id('shiftFreeA')]);
        self::assertStatus(200, $this->api);
        self::assertSame($this->id('shiftFreeA'), $this->api->json()['shiftId']);
        self::assertSame($this->at('+8 hours'), $this->api->json()['startsAt']);
    }

    public function testARefusedAcceptLeavesNothingBehind(): void
    {
        $shifts = $this->api->dbInt('SELECT COUNT(*) FROM volunteer_shift');
        // La plage créée recoupe `shiftA`, où la personne est déjà affectée.
        $this->accept('wishMineA', ['mode' => 'create_shift', 'startsAt' => $this->at('+3 hours'), 'endsAt' => $this->at('+5 hours')]);
        self::assertConflict($this->api, 'assignment_overlap');
        self::assertSame($shifts, $this->api->dbInt('SELECT COUNT(*) FROM volunteer_shift'));
        self::assertSame('pending', $this->column('shift_wish', 'status', 'wishMineA'));
    }

    public function testDeclinedWish(): void
    {
        $this->actor()->post('/api/shift-wishes/'.$this->id('wishA').'/decline', ['message' => 'Déjà au complet']);
        self::assertStatus(200, $this->api);
        self::assertSame(['be-unassigned@matrix.test : Souhait non retenu : Accueil du public — Festival A'], $this->sent());
        self::assertStringContainsString('Déjà au complet', (string) $this->emails()[0]->getTextBody());
    }

    public function testAssignmentChecks(): void
    {
        self::assertViolation($this->assign('shiftA', 'volunteerB'), 'volunteerId', 'volunteer.unknown');
        self::assertConflict($this->assign('shiftA', 'volunteerPendingA'), 'volunteer_not_accepted');
        self::assertConflict($this->assign('shiftA', 'volunteerA'), 'assignment_overlap');
        self::assertSame([$this->id('shiftA')], array_column(self::problemRows($this->api, 'conflicts'), 'shiftId'));

        $this->set('volunteer_shift', 'shiftA', ['max_volunteers' => 2]);
        self::assertConflict($this->assign('shiftA', 'volunteerUnassignedA', true), 'shift_full');
        self::assertSame([2, 2], [$this->api->json()['maxVolunteers'], $this->api->json()['filled']]);
    }

    public function testOnlyAvailabilityCanBeForced(): void
    {
        $this->api->em()->getConnection()->executeStatement('UPDATE volunteer_availability SET ends_at = starts_at + INTERVAL \'1 hour\'');
        $this->api->em()->clear();
        self::assertConflict($this->assign('shiftA', 'volunteerUnassignedA'), 'outside_availability');
        self::assertTrue($this->api->json()['forceable']);
        self::assertStatus(201, $this->assign('shiftA', 'volunteerUnassignedA', true));
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM shift_assignment WHERE availability_forced'));
        // Sans disponibilité déclarée, aucune contrainte.
        self::assertStatus(201, $this->assign('shiftA', 'volunteerManualA'));
    }

    public function testAttendance(): void
    {
        $url = '/api/shift-assignments/'.$this->id('assignmentA');
        $this->actor()->post($url.'/check-in', ['at' => $this->at('+2 hours')]);
        self::assertStatus(200, $this->api);
        self::assertFalse($this->api->json()['hostDeclared']);
        $this->api->post($url.'/check-out', ['at' => $this->at('+1 hour')]);
        self::assertViolation($this->api, 'at', 'range.invalid');
        $this->api->post($url.'/check-out', ['at' => $this->at('+3 hours')]);
        self::assertStatus(200, $this->api);
        $this->api->post($url.'/remove', ['version' => $this->api->json()['version']]);
        self::assertConflict($this->api, 'invalid_state');
        $this->api->post($url.'/reset-attendance');
        self::assertStatus(200, $this->api);
        self::assertSame('assigned', $this->api->json()['status']);
        self::assertArrayNotHasKey('arrivedAt', $this->api->json());
    }

    public function testResettingAnAbsenceChecksThePlaceAgain(): void
    {
        $url = '/api/shift-assignments/'.$this->id('assignmentA');
        $this->set('volunteer_shift', 'shiftA', ['max_volunteers' => 2]);
        $this->actor()->post($url.'/mark-absent');
        self::assertStatus(200, $this->api);
        self::assertStatus(201, $this->assign('shiftA', 'volunteerUnassignedA'));
        $this->actor()->post($url.'/reset-attendance');
        self::assertConflict($this->api, 'shift_full');
    }

    public function testHostCheckIn(): void
    {
        $url = '/api/shift-assignments/'.$this->id('assignmentA');
        $this->actor(Actor::AN)->post($url.'/host-check-in');
        self::assertConflict($this->api, 'outside_check_window');
        self::assertSame([$this->at('+0 hours'), $this->at('+6 hours')], [$this->api->json()['opensAt'], $this->api->json()['closesAt']]);

        $this->set('volunteer_shift', 'shiftA', ['starts_at' => '2027-03-20 11:00:00+00', 'ends_at' => '2027-03-20 12:00:00+00']);
        $this->actor(Actor::AN)->post($url.'/host-check-in');
        self::assertStatus(200, $this->api);
        self::assertSame('1', $this->column('shift_assignment', 'CASE WHEN host_declared THEN 1 ELSE 0 END', 'assignmentA'));
        $this->api->post($url.'/host-check-in');
        self::assertConflict($this->api, 'invalid_state');

        // L'animateur lit nom et pointage, rien d'autre (annexe B).
        $this->api->get('/api/sessions/'.$this->id('sessionA').'/volunteers');
        self::assertStringNotContainsString($this->id('volunteerA'), $this->api->content());
        self::assertStringNotContainsString('@matrix.test', $this->api->content());
    }

    public function testVolunteerRequests(): void
    {
        $url = '/api/sessions/'.$this->id('sessionA').'/volunteer-requests';
        for ($i = 2; $i <= 5; ++$i) {
            $this->actor(Actor::AN)->post($url, ['count' => 1]);
            self::assertStatus(201, $this->api);
        }
        $this->api->post($url, ['count' => 1]);
        self::assertConflict($this->api, 'request_limit');
        self::assertSame(4, $this->api->dbInt("SELECT COUNT(*) FROM digest_item WHERE kind = 'volunteer_request'"));

        $fulfil = '/api/volunteer-requests/'.$this->id('volunteerRequestA').'/fulfil';
        $body = ['startsAt' => $this->at('+2 hours'), 'endsAt' => $this->at('+4 hours'), 'minVolunteers' => 2];
        $this->actor()->post($fulfil, ['postId' => $this->id('postB')] + $body);
        self::assertViolation($this->api, 'postId', 'post.unknown');
        $this->api->post($fulfil, ['postId' => $this->id('postA')] + $body);
        self::assertStatus(200, $this->api);
        $shift = self::str($this->api->json()['shiftId']);
        self::assertSame($this->id('sessionA'), $this->api->dbString('SELECT session_id FROM volunteer_shift WHERE id = :id', ['id' => $shift]));
        $this->api->post($fulfil, ['postId' => $this->id('postA')] + $body);
        self::assertConflict($this->api, 'invalid_state');
        self::assertSame(['an@matrix.test : Demande de bénévoles acceptée : Les Ombres d\'Esteren'], $this->sent());
    }

    public function testSessionCancellationUnlinksShiftsAndClosesRequests(): void
    {
        $this->actor()->post('/api/sessions/'.$this->id('sessionA').'/cancel', ['reason' => 'Animatrice malade', 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertNull($this->column('volunteer_shift', 'session_id', 'shiftA'));
        self::assertSame('assigned', $this->column('shift_assignment', 'status', 'assignmentA'), 'BENO-R2 : les affectations restent.');
        self::assertSame('declined', $this->column('volunteer_request', 'status', 'volunteerRequestA'));
        self::assertNotEmpty(array_filter($this->sent(), static fn (string $line): bool => str_contains($line, 'Créneaux bénévoles à revoir')), implode("\n", $this->sent()));
    }

    /**
     * Instants envoyés avec un décalage (`+02:00`), juste après minuit à Paris — la veille en UTC.
     */
    public function testInstantsKeepTheirOffset(): void
    {
        $day = substr($this->at('+12 hours'), 0, 10);
        $shift = function (string $from, string $to) use ($day): string {
            $this->actor()->post('/api/volunteer-posts/'.$this->id('postEmptyA').'/shifts', ['startsAt' => $day.'T'.$from.':00+02:00', 'endsAt' => $day.'T'.$to.':00+02:00', 'minVolunteers' => 2]);
            self::assertStatus(201, $this->api);

            return self::str($this->api->json()['id']);
        };
        [$first, $adjacent, $overlapping] = [$shift('00:30', '01:30'), $shift('01:30', '02:00'), $shift('01:00', '01:45')];
        $assign = function (string $id): void {
            $this->actor()->post('/api/volunteer-shifts/'.$id.'/assignments', ['volunteerId' => $this->id('volunteerManualA')]);
        };
        $assign($first);
        self::assertStatus(201, $this->api);
        $assign($adjacent);
        self::assertStatus(201, $this->api);
        $assign($overlapping);
        self::assertConflict($this->api, 'assignment_overlap');
        self::assertCount(2, self::problemRows($this->api, 'conflicts'));

        $url = '/api/events/'.$this->id('eventA');
        $this->api->get($url.'/shift-assignments?day='.$day);
        self::assertEqualsCanonicalizing([$first, $adjacent], self::strings($this->api->members(), 'shiftId'));
        $eve = substr($this->at('+0 hours'), 0, 10);
        $this->api->get($url.'/shift-assignments?day='.$eve);
        self::assertNotContains($first, self::strings($this->api->members(), 'shiftId'));

        $this->api->get($url.'/volunteer-coverage?day='.$day);
        self::assertSame([
            [$day.'T00:30:00+02:00', 2, 1],
            [$day.'T01:00:00+02:00', 4, 1],
            [$day.'T01:30:00+02:00', 4, 1],
        ], array_map(static fn (array $slice): array => [$slice['startsAt'], $slice['needed'], $slice['filled']], self::rows($this->api->json()['slices'])));
        $this->api->get($url.'/volunteer-coverage?day='.$eve);
        self::assertNotContains($this->id('postEmptyA'), self::strings(self::rows($this->api->json()['slices']), 'postId'));
    }
}
