<?php

declare(strict_types=1);

namespace App\Tests\Volunteer;

use App\Tests\Security\Matrix\Actor;

/**
 * « Mon bénévolat », par compte et par lien signé (BEN-04 à BEN-09, SEC-07, SEC-17, SEC-22).
 */
final class VolunteeringTest extends VolunteerApiTestCase
{
    public function testMyVolunteeringOnlyContainsMyOwn(): void
    {
        $api = $this->actor(Actor::BE_ASSIGNED);
        $api->get('/api/me/volunteering');
        self::assertSame([$this->id('volunteerA')], array_column($api->members(), 'id'));
        $api->get('/api/me/schedule');
        self::assertStatus(200, $api);
        $kinds = array_count_values(array_map(static fn (array $row): string => self::str($row['kind']), $api->members()));
        self::assertSame(2, $kinds['volunteering'] ?? 0, 'Les deux affectations, jamais un souhait.');
    }

    public function testInternalAndForeignPostsLookUnknown(): void
    {
        $url = '/api/me/volunteering/'.$this->id('volunteerA').'/wishes';
        $api = $this->actor(Actor::BE_ASSIGNED);
        $answers = [];
        foreach ([$this->id('postA2'), $this->id('postB'), '0190a000-0000-7000-8000-000000000000'] as $post) {
            $api->post($url, ['postId' => $post, 'startsAt' => $this->at('+20 hours'), 'endsAt' => $this->at('+21 hours')]);
            self::assertViolation($api, 'postId', 'post.unknown');
            $answers[] = $api->content();
        }
        self::assertCount(1, array_unique($answers));
        $api->post($url, ['postId' => $this->id('postA'), 'shiftId' => $this->id('shiftNoTeamA')]);
        self::assertViolation($api, 'shiftId', 'shift.unknown');
    }

    public function testWishLimitAndDuplicates(): void
    {
        $url = '/api/me/volunteering/'.$this->id('volunteerUnassignedA').'/wishes';
        $api = $this->actor(Actor::BE_UNASSIGNED);
        $api->post($url, ['postId' => $this->id('postA'), 'shiftId' => $this->id('shiftWishA')]);
        self::assertViolation($api, 'shiftId', 'wish.duplicate');
        $api->em()->getConnection()->executeStatement("INSERT INTO shift_wish (id, volunteer_id, post_id, starts_at, ends_at, created_at, status) SELECT gen_random_uuid(), volunteer_id, post_id, starts_at, ends_at, created_at, 'pending' FROM shift_wish CROSS JOIN generate_series(1, 49) WHERE id = :id", ['id' => $this->id('wishA')]);
        $api->post($url, ['postId' => $this->id('postA'), 'startsAt' => $this->at('+20 hours'), 'endsAt' => $this->at('+21 hours')]);
        self::assertConflict($api, 'wish_limit');
    }

    public function testSelfService(): void
    {
        $url = '/api/me/volunteering/'.$this->id('volunteerUnassignedA');
        $api = $this->actor(Actor::BE_UNASSIGNED);
        $api->get($url.'/self-service-shifts');
        self::assertSame([$this->id('shiftSelfA')], array_column($api->members(), 'id'));
        foreach (['shiftA', 'shiftSelfB'] as $shift) {
            $api->post($url.'/self-assign', ['shiftId' => $this->id($shift)]);
            self::assertViolation($api, 'shiftId', 'shift.unknown');
        }
        $this->set('volunteer_shift', 'shiftSelfA', ['min_volunteers' => 0, 'max_volunteers' => 0]);
        $this->actor(Actor::BE_UNASSIGNED)->post($url.'/self-assign', ['shiftId' => $this->id('shiftSelfA')]);
        self::assertConflict($api, 'shift_full');
        self::assertArrayNotHasKey('maxVolunteers', $api->json(), 'BENO-R4 : ni maximum ni effectif.');
        $this->set('volunteer_shift', 'shiftSelfA', ['max_volunteers' => 1]);
        $this->actor(Actor::BE_UNASSIGNED)->post($url.'/self-assign', ['shiftId' => $this->id('shiftSelfA')]);
        self::assertStatus(200, $api);
        self::assertSame(1, $api->dbInt("SELECT COUNT(*) FROM shift_assignment WHERE origin = 'self_service'"));
        $api->get($url.'/self-service-shifts');
        self::assertSame([[true, true]], array_map(static fn (array $row): array => [$row['full'], $row['assigned']], $api->members()));
    }

    public function testResignationFarAheadWaitsForTheDigest(): void
    {
        $api = $this->actor(Actor::BE_ASSIGNED);
        $api->post('/api/me/shift-assignments/'.$this->id('assignmentA').'/resign');
        self::assertStatus(200, $api);
        self::assertArrayNotHasKey('instructions', $api->json(), 'Q-b17 : plus de consignes après désistement.');
        self::assertSame([], $this->sent());
        self::assertSame(1, $api->dbInt("SELECT COUNT(*) FROM digest_item WHERE kind = 'volunteer_resignation'"));
        $api->post('/api/me/shift-assignments/'.$this->id('assignmentA').'/resign');
        self::assertConflict($api, 'invalid_state');
    }

    public function testLateResignationIsAnnouncedAtOnce(): void
    {
        $this->set('volunteer_shift', 'shiftA', ['starts_at' => '2027-03-20 20:00:00+00', 'ends_at' => '2027-03-20 22:00:00+00']);
        $this->actor(Actor::BE_ASSIGNED)->post('/api/me/shift-assignments/'.$this->id('assignmentA').'/resign');
        self::assertStatus(200, $this->api);
        self::assertContains('ge@matrix.test : Désistement de dernière minute : Accueil du public — Festival A', $this->sent());
    }

    public function testCheckedInAssignmentsSurviveAWithdrawal(): void
    {
        $this->set('shift_assignment', 'assignmentA', ['status' => 'present']);
        $this->actor(Actor::BE_ASSIGNED)->post('/api/me/volunteering/'.$this->id('volunteerA').'/withdraw', ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame('present', $this->column('shift_assignment', 'status', 'assignmentA'));
        self::assertSame('withdrawn', $this->column('shift_wish', 'status', 'wishMineA'));
        $this->api->put('/api/me/volunteering/'.$this->id('volunteerA'), ['name' => 'Moi', 'version' => 2]);
        self::assertConflict($this->api, 'invalid_state');
    }

    public function testRenamingAnAcceptedVolunteerWarnsManagers(): void
    {
        $this->actor(Actor::BE_ASSIGNED)->put('/api/me/volunteering/'.$this->id('volunteerA'), ['name' => 'Nouveau nom', 'version' => 1, 'availabilities' => [['startsAt' => $this->at('+0 hours'), 'endsAt' => $this->at('+9 hours')]]]);
        self::assertStatus(200, $this->api);
        self::assertContains('ge@matrix.test : Nom modifié : Nouveau nom — Festival A', $this->sent());
    }

    public function testALinkOnlyReachesItsOwnApplication(): void
    {
        self::assertStatus(200, $this->link('view', ['token' => $this->token('volunteerManageToken')]));
        self::assertSame('Bénévole sans compte', $this->api->json()['name']);
        self::assertStringNotContainsString('Note interne', $this->api->content());
        self::assertStringNotContainsString('sans compte B', $this->api->content(), 'Même adresse, autre évènement.');
        foreach (['withdraw-wish' => ['wishA', 'wishLinkB'], 'resign' => ['assignmentA', 'assignmentLinkB']] as $action => $targets) {
            foreach ($targets as $target) {
                self::assertStatus(404, $this->link($action, ['token' => $this->token('volunteerManageToken'), 'targetId' => $this->id($target)]));
            }
        }
    }

    public function testWithdrawalByLinkKillsTheLink(): void
    {
        self::assertStatus(200, $this->link('withdraw', ['token' => $this->token('volunteerManageToken')]));
        self::assertSame('withdrawn', $this->column('volunteer', 'status', 'volunteerLinkA'));
        self::assertSame('resigned', $this->column('shift_assignment', 'status', 'assignmentLinkA'));
        self::assertStatus(400, $this->link('view', ['token' => $this->token('volunteerManageToken')]));
        self::assertSame('invalid_token', $this->api->code());
    }

    public function testAttachingAManualSheet(): void
    {
        $token = $this->token('volunteerManualToken');
        $this->actor(Actor::PA_OTHER)->post('/api/volunteer-links/attach', ['token' => $token]);
        self::assertStatus(403, $this->api);
        self::assertSame('wrong_account', $this->api->code());
        $this->actor(Actor::USER)->post('/api/volunteer-links/attach', ['token' => $token]);
        self::assertStatus(200, $this->api);
        self::assertSame($this->id('volunteerManualA'), $this->api->json()['id']);
        self::assertSame($this->id('userUSER'), $this->column('volunteer', 'user_id', 'volunteerManualA'));
        self::assertStatus(400, $this->link('view', ['token' => $token]), 'Le lien ne vaut plus rien une fois la fiche rattachée.');
    }

    public function testDeletionRequestIsAnnouncedOnce(): void
    {
        for ($i = 0; $i < 2; ++$i) {
            self::assertStatus(202, $this->link('request-deletion', ['token' => $this->token('volunteerManualToken')]));
        }
        self::assertCount(1, array_filter($this->sent(), static fn (string $line): bool => str_starts_with($line, 'ge@matrix.test : Suppression de fiche demandée')));
        self::assertNotNull($this->column('volunteer', 'deletion_requested_at', 'volunteerManualA'));
    }
}
