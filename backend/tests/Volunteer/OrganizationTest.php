<?php

declare(strict_types=1);

namespace App\Tests\Volunteer;

use App\Tests\Security\Matrix\Actor;

/**
 * Équipes, postes, créneaux et couverture (BENO-01 à BENO-04) : ce que voit chaque responsable,
 * références croisées (SEC-07), blocages de suppression (RT-03).
 */
final class OrganizationTest extends VolunteerApiTestCase
{
    public function testALeadOnlySeesTheirOwnTeam(): void
    {
        $event = '/api/events/'.$this->id('eventA');
        foreach ([[Actor::RE, 'teamA', 'postA'], [Actor::RE_OTHER, 'teamA2', 'postA2']] as [$actor, $team, $post]) {
            $api = $this->actor($actor);
            $api->get($event.'/volunteer-teams');
            self::assertSame([$this->id($team)], array_column($api->members(), 'id'));
            self::assertSame([[]], array_column($api->members(), 'leads'), 'Q-b10 : jamais les autres responsables.');

            $api->get($event.'/volunteer-posts');
            self::assertContains($this->id($post), array_column($api->members(), 'id'));
            self::assertSame([$this->id($team)], array_values(array_unique(self::strings($api->members(), 'teamId'))));
            $posts = self::strings($api->members(), 'id');

            foreach (['volunteer-shifts', 'shift-wishes', 'shift-assignments'] as $list) {
                $api->get($event.'/'.$list.'?itemsPerPage=100');
                self::assertNotEmpty($api->members(), $list);
                self::assertSame([], array_diff(self::strings($api->members(), 'postId'), $posts), $list);
            }
            $api->get($event.'/volunteer-coverage');
            self::assertSame([], array_diff(self::strings(self::rows($api->json()['slices']), 'postId'), $posts));
        }
        $this->actor(Actor::RE)->delete('/api/volunteer-posts/'.$this->id('postA2'));
        self::assertStatus(404, $this->api);
    }

    /**
     * Un responsable retrouve ses équipes et leur évènement, sans devenir gestionnaire (ROL-01).
     */
    public function testALeadFindsTheirTeamsAndEvents(): void
    {
        $api = $this->actor(Actor::RE);
        $api->get('/api/me/volunteer-teams');
        self::assertStatus(200, $api);
        self::assertSame([$this->id('teamA')], array_column($api->members(), 'id'));
        self::assertSame([$this->id('eventA')], array_column($api->members(), 'eventId'));
        $team = $api->members()[0];
        // Ses compteurs sont ceux de ses propres lectures.
        $api->get('/api/events/'.$this->id('eventA').'/volunteer-coverage');
        self::assertSame(\count(self::rows($api->json()['understaffedShifts'])), $team['understaffedShifts']);
        $api->get('/api/events/'.$this->id('eventA').'/shift-wishes?status=pending');
        self::assertSame($api->json()['totalItems'], $team['pendingWishes']);

        $api->get('/api/events');
        self::assertSame([], $api->members());
        $this->actor()->get('/api/me/volunteer-teams');
        self::assertSame([], $this->api->members(), 'Un gestionnaire ne dirige pas d\'équipe pour autant.');

        $this->set('event', 'eventA', ['status' => 'archived']);
        $this->actor(Actor::RE)->get('/api/me/volunteer-teams');
        self::assertSame([], $this->api->members(), 'Q-b06 : plus d\'accès une fois l\'évènement archivé.');
    }

    /**
     * BENO-01, BENO-03 : de quoi situer un poste et lier un créneau à une séance, rien de plus.
     */
    public function testChoicesOfALeadAreBounded(): void
    {
        $event = '/api/events/'.$this->id('eventA');
        $this->actor(Actor::RE)->get($event.'/volunteer-sessions?itemsPerPage=100');
        self::assertContains($this->id('sessionA'), array_column($this->api->members(), 'id'));
        self::assertNotContains($this->id('sessionB'), array_column($this->api->members(), 'id'));
        self::assertNotContains($this->id('sessionCancelledA'), array_column($this->api->members(), 'id'));

        $this->set('session', 'sessionA', ['visible' => false]);
        $this->actor(Actor::RE)->get($event.'/volunteer-sessions?itemsPerPage=100');
        self::assertNotContains($this->id('sessionA'), array_column($this->api->members(), 'id'), 'Séance masquée : aux gestionnaires seulement.');
        $this->actor()->get($event.'/volunteer-sessions?itemsPerPage=100');
        self::assertContains($this->id('sessionA'), array_column($this->api->members(), 'id'));

        $this->actor(Actor::RE)->get($event.'/volunteer-locations');
        self::assertContains($this->id('locationRoomA'), array_column($this->api->members(), 'id'));
        self::assertNotContains($this->id('locationRoomB'), array_column($this->api->members(), 'id'));
        $this->set('location', 'locationRoomA', ['active' => false]);
        $this->actor(Actor::RE)->get($event.'/volunteer-locations');
        self::assertNotContains($this->id('locationRoomA'), array_column($this->api->members(), 'id'));
    }

    public function testAcceptedVolunteersForALead(): void
    {
        $api = $this->actor(Actor::RE);
        $api->get('/api/events/'.$this->id('eventA').'/accepted-volunteers?itemsPerPage=100');
        self::assertStatus(200, $api);
        $rows = array_column($api->members(), null, 'id');
        self::assertArrayHasKey($this->id('volunteerManualA'), $rows);
        foreach (['volunteerPendingA', 'volunteerDeclinedA', 'volunteerUnconfirmedA', 'volunteerB'] as $hidden) {
            self::assertArrayNotHasKey($this->id($hidden), $rows, $hidden);
        }
        // Seul le souhait sur un poste de l'équipe apparaît, pas celui de la buvette.
        self::assertSame([$this->id('postA')], array_column(self::rows($rows[$this->id('volunteerA')]['wishes']), 'postId'));
        // Contact : un souhait sur l'équipe, ou une affectation pas posée par le gestionnaire seul (SEC-05).
        self::assertTrue($rows[$this->id('volunteerA')]['contactReadable']);
        self::assertFalse($rows[$this->id('volunteerManualA')]['contactReadable']);
        self::assertFalse($rows[$this->id('volunteerOfTeamA2')]['contactReadable']);
        self::assertStringNotContainsString('@matrix.test', $api->content());
        self::assertStringNotContainsString('+33', $api->content());
        self::assertStringNotContainsString('Note interne', $api->content());
    }

    public function testTeamWithPostsCannotBeDeleted(): void
    {
        $api = $this->actor();
        $api->delete('/api/volunteer-teams/'.$this->id('teamA'));
        self::assertConflict($api, 'has_dependents');
        self::assertEqualsCanonicalizing([$this->id('postA'), $this->id('postEmptyA')], array_column(self::problemRows($api, 'blockers'), 'objectId'));
        $api->delete('/api/volunteer-teams/'.$this->id('teamEmptyA'));
        self::assertStatus(204, $api);
        self::assertContains('volunteer.team.deleted', $this->auditActions('eventA'));
    }

    public function testPostReferences(): void
    {
        $api = $this->actor();
        $url = '/api/events/'.$this->id('eventA').'/volunteer-posts';
        $api->post($url, ['name' => 'Poste', 'teamId' => $this->id('teamB')]);
        self::assertViolation($api, 'teamId', 'team.unknown');
        $api->post($url, ['name' => 'Poste', 'locationId' => $this->id('locationRoomB')]);
        self::assertViolation($api, 'locationId', 'location.unknown');
        $api->post($url, ['name' => 'Poste', 'locationId' => $this->id('locationRoomA'), 'freeLocation' => 'Parking']);
        self::assertViolation($api, 'freeLocation', 'location.exclusive');

        // Un responsable ne fait pas passer un poste à une autre équipe, ni hors équipe.
        $api = $this->actor(Actor::RE);
        foreach ([$this->id('teamA2'), null] as $team) {
            $api->put('/api/volunteer-posts/'.$this->id('postA'), ['name' => 'Poste', 'version' => 1, 'teamId' => $team]);
            self::assertStatus(404, $api);
        }
        self::assertSame($this->id('teamA'), $this->column('volunteer_post', 'team_id', 'postA'));
    }

    public function testMovingAPostOnlyChangesItsOwnVersion(): void
    {
        $api = $this->actor();
        $api->post('/api/volunteer-posts/'.$this->id('postEmptyA').'/move', ['position' => 0, 'version' => 1]);
        self::assertStatus(200, $api);
        self::assertSame(['0', '2'], [$this->column('volunteer_post', 'position', 'postEmptyA'), $this->column('volunteer_post', 'version', 'postEmptyA')]);
        self::assertSame(['1', '1'], [$this->column('volunteer_post', 'position', 'postA'), $this->column('volunteer_post', 'version', 'postA')]);
        $api->post('/api/volunteer-posts/'.$this->id('postEmptyA').'/move', ['position' => 0, 'version' => 1]);
        self::assertConflict($api, 'stale_object');
    }

    public function testPostWithShiftsCannotBeDeleted(): void
    {
        $api = $this->actor();
        $api->delete('/api/volunteer-posts/'.$this->id('postA'));
        self::assertConflict($api, 'has_dependents');
        $codes = array_count_values(array_map(static fn (array $row): string => self::str($row['code']), self::problemRows($api, 'blockers')));
        self::assertSame(['shift_wish', 'volunteer_shift'], array_values(array_intersect(['shift_wish', 'volunteer_shift'], array_keys($codes))));
    }

    public function testShiftReferencesAndCapacity(): void
    {
        $api = $this->actor();
        $shift = '/api/volunteer-shifts/'.$this->id('shiftA');
        $body = ['postId' => $this->id('postA'), 'startsAt' => $this->at('+2 hours'), 'endsAt' => $this->at('+4 hours'), 'version' => 1, 'minVolunteers' => 1, 'maxVolunteers' => 4];
        $api->put($shift, ['sessionId' => $this->id('sessionB')] + $body);
        self::assertViolation($api, 'sessionId', 'session.unknown');
        $api->put($shift, ['postId' => $this->id('postB')] + $body);
        self::assertViolation($api, 'postId', 'post.unknown');
        $api->put($shift, ['endsAt' => $this->at('+1 hour')] + $body);
        self::assertViolation($api, 'endsAt', 'range.invalid');
        $api->put($shift, ['maxVolunteers' => 1] + $body);
        self::assertConflict($api, 'capacity_below_assigned');
        self::assertSame(2, $api->json()['filled']);
        $api->post($shift.'/duplicate', ['startsAt' => $this->at('+12 hours'), 'endsAt' => $this->at('+13 hours'), 'postId' => $this->id('postB')]);
        self::assertViolation($api, 'postId', 'post.unknown');
        $api->post('/api/volunteer-posts/'.$this->id('postA').'/shifts/from-session', ['sessionId' => $this->id('sessionB')]);
        self::assertViolation($api, 'sessionId', 'session.unknown');

        // Un responsable ne déplace pas un créneau vers un poste d'une autre équipe.
        $api = $this->actor(Actor::RE);
        $api->put($shift, ['postId' => $this->id('postA2')] + $body);
        self::assertViolation($api, 'postId', 'post.unknown');
    }

    public function testRescheduledShiftWarnsOnlyActiveVolunteersAndRefusesOverlap(): void
    {
        $api = $this->actor();
        $body = ['postId' => $this->id('postA'), 'version' => 1, 'minVolunteers' => 1, 'maxVolunteers' => 4, 'sessionId' => $this->id('sessionA')];
        self::assertStatus(201, $this->assign('shiftSelfA', 'volunteerA'));

        $api->put('/api/volunteer-shifts/'.$this->id('shiftA'), ['startsAt' => $this->at('+4 hours'), 'endsAt' => $this->at('+6 hours')] + $body);
        self::assertConflict($api, 'assignment_overlap');
        self::assertSame([$this->id('volunteerA')], array_column(self::problemRows($api, 'conflicts'), 'volunteerId'));

        $before = \count($this->sent());
        $api->put('/api/volunteer-shifts/'.$this->id('shiftA'), ['startsAt' => $this->at('+1 hour'), 'endsAt' => $this->at('+3 hours')] + $body);
        self::assertStatus(200, $api);
        $sent = array_filter($this->sent(), static fn (string $line): bool => str_contains($line, 'Affectation modifiée'));
        self::assertCount(2, $sent, implode("\n", $this->sent()));
        self::assertGreaterThan($before, \count($this->sent()));
        $changed = $api->json();
        $api->put('/api/volunteer-shifts/'.$this->id('shiftA'), ['startsAt' => $this->at('+1 hour'), 'endsAt' => $this->at('+3 hours'), 'version' => $changed['version'], 'maxVolunteers' => 5] + $body);
        self::assertStatus(200, $api);
        self::assertCount(2, array_filter($this->sent(), static fn (string $line): bool => str_contains($line, 'Affectation modifiée')), 'Sans changement d\'horaire, personne n\'est prévenu.');
    }

    public function testBatch(): void
    {
        $api = $this->actor();
        $day = substr($this->at('+0 hours'), 0, 10);
        $count = $api->dbInt('SELECT COUNT(*) FROM volunteer_shift');
        $url = '/api/volunteer-posts/'.$this->id('postEmptyA').'/shifts/batch';
        $body = ['days' => [$day], 'dayStart' => '09:00', 'dayEnd' => '13:00', 'durationMinutes' => 60, 'breakMinutes' => 30, 'minVolunteers' => 2, 'maxVolunteers' => 3];
        $api->post($url.'?dryRun=true', $body);
        self::assertStatus(200, $api);
        self::assertFalse($api->json()['applied']);
        self::assertCount(3, self::rows($api->json()['created']));
        self::assertSame($count, $api->dbInt('SELECT COUNT(*) FROM volunteer_shift'));
        $api->post($url, $body);
        self::assertStatus(200, $api);
        self::assertSame($count + 3, $api->dbInt('SELECT COUNT(*) FROM volunteer_shift'));
        $api->post($url, ['maxVolunteers' => 1] + $body);
        self::assertViolation($api, 'maxVolunteers', 'capacity.invalid');
        $api->post($url, ['durationMinutes' => 5, 'breakMinutes' => 0, 'dayStart' => '00:00', 'dayEnd' => '23:59'] + $body);
        self::assertViolation($api, 'days', 'batch.too_many');
    }

    public function testShiftDeletion(): void
    {
        $api = $this->actor();
        $api->delete('/api/volunteer-shifts/'.$this->id('shiftA'));
        self::assertConflict($api, 'has_dependents');

        $api->delete('/api/volunteer-shifts/'.$this->id('shiftWishA'));
        self::assertStatus(204, $api);
        self::assertSame('declined', $this->column('shift_wish', 'status', 'wishA'));
        self::assertNotNull($this->column('shift_wish', 'starts_at', 'wishA'), 'BENO-R5 : le souhait garde son horaire.');
    }

    public function testCoverage(): void
    {
        $api = $this->actor();
        $url = '/api/events/'.$this->id('eventA').'/volunteer-coverage';
        $api->get($url);
        self::assertStatus(200, $api);
        $understaffed = array_column(self::rows($api->json()['understaffedShifts']), 'missing', 'shiftId');
        // En manque : shiftA2 (3 voulus, 1 affecté), puis les créneaux sans personne ; jamais un créneau fini.
        self::assertSame([$this->id('shiftA2') => 2, $this->id('shiftSelfA') => 1, $this->id('shiftWishA') => 1, $this->id('shiftFreeA') => 1, $this->id('shiftNoTeamA') => 1], $understaffed);
        self::assertEquals(2 * 2 + 4, $api->json()['hoursToFill']);

        $api->get($url.'?day='.substr($this->at('+30 hours'), 0, 10));
        self::assertSame([], $api->json()['slices']);
    }

    public function testTeamLeadInvitation(): void
    {
        $guest = $this->user(Actor::USER);
        $payload = ['type' => 'team_lead', 'targetId' => $this->id('teamEmptyA'), 'email' => $guest->getEmail()];
        $this->actor(Actor::RE)->post('/api/invitations', $payload);
        self::assertStatus(404, $this->api, 'Un responsable n\'en invite pas d\'autres.');
        $this->actor()->post('/api/invitations', $payload);
        self::assertStatus(202, $this->api);
        $this->api->as($guest)->get('/api/events/'.$this->id('eventA').'/volunteer-posts');
        self::assertStatus(404, $this->api, 'Invité, pas encore responsable.');
        $this->api->get('/api/me/invitations');
        $this->api->post('/api/me/invitations/'.self::str($this->api->members()[0]['id']).'/accept');
        self::assertStatus(204, $this->api);
        $this->api->get('/api/events/'.$this->id('eventA').'/volunteer-posts');
        self::assertStatus(200, $this->api);
        self::assertSame([], $this->api->members());

        $this->actor(Actor::RE)->delete('/api/team-leads/'.$this->id('teamLeadA'));
        self::assertStatus(404, $this->api);
        $this->actor()->delete('/api/team-leads/'.$this->id('teamLeadA'));
        self::assertStatus(204, $this->api);
        self::assertContains('volunteer.team_lead.removed', $this->auditActions('eventA'));
        $this->actor(Actor::RE)->get('/api/events/'.$this->id('eventA').'/volunteer-posts');
        self::assertStatus(404, $this->api, 'Le retrait vaut tout de suite.');
    }
}
