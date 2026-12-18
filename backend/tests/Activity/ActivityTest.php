<?php

declare(strict_types=1);

namespace App\Tests\Activity;

use App\Account\Deletion\AccountDeletion;
use App\State\Activity\CoHostInvitationType;
use App\Tests\Registration\HostingApiTestCase;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\Services;

/**
 * Activités de l'animateur, co-animateurs, mises à jour à valider (PROP-01 à PROP-03, PROP-12,
 * PROP-14).
 */
final class ActivityTest extends HostingApiTestCase
{
    public function testEveryoneListsOnlyTheirOwnActivities(): void
    {
        $this->actor(Actor::AN)->get('/api/me/activities');
        self::assertEqualsCanonicalizing([$this->id('activityA')], array_column($this->api->members(), 'id'));
        $this->actor(Actor::AN_PENDING)->get('/api/me/activities');
        self::assertEqualsCanonicalizing([$this->id('activityPendingA'), $this->id('activityDeclinedA')], array_column($this->api->members(), 'id'));
        $this->api->as($this->user('HostB'))->get('/api/me/activities');
        self::assertSame([$this->id('activityB')], array_column($this->api->members(), 'id'));
    }

    public function testAManagerHasNoActivityOfTheirOwn(): void
    {
        $this->actor(Actor::GE)->get('/api/me/activities');
        self::assertStatus(200, $this->api);
        self::assertSame([], $this->api->members());
    }

    public function testTheContentIsSanitizedAndABlankNameRefused(): void
    {
        $this->actor(Actor::USER)->post('/api/activities', ['name' => ' Initiation ', 'type' => 'workshop', 'description' => '<p>Bonjour<script>alert(1)</script></p>', 'audience' => '  ']);
        self::assertStatus(201, $this->api);
        self::assertSame('Initiation', $this->api->json()['name']);
        self::assertStringNotContainsString('script', $this->api->string('description'));
        self::assertArrayNotHasKey('audience', $this->api->json());

        $this->api->post('/api/activities', ['name' => '   ', 'type' => 'workshop']);
        self::assertStatus(422, $this->api);
    }

    public function testTwentyActivitiesAtMost(): void
    {
        $this->actor(Actor::USER);
        for ($i = 1; $i <= 20; ++$i) {
            $this->api->post('/api/activities', ['name' => 'Activité '.$i, 'type' => 'other']);
            self::assertStatus(201, $this->api);
        }
        $this->api->post('/api/activities', ['name' => 'Une de trop', 'type' => 'other']);
        self::assertConflict($this->api, 'activity_limit');
        self::assertSame(20, $this->api->json()['limit']);
    }

    public function testAPendingInvitationGivesNoRightAndAcceptanceMakesACoHostToValidate(): void
    {
        $guest = $this->user(Actor::CO_HOST_PENDING);
        $activity = $this->id('activityA');
        $this->actor(Actor::AN)->post('/api/invitations', ['type' => CoHostInvitationType::CODE, 'targetId' => $activity, 'email' => $guest->getEmail()]);
        self::assertStatus(202, $this->api);

        $this->api->as($guest)->get('/api/activities/'.$activity);
        self::assertStatus(404, $this->api);
        $this->api->get('/api/me/proposals/'.$this->id('proposalA'));
        self::assertStatus(404, $this->api);

        $this->api->get('/api/me/invitations');
        $invitation = self::str($this->api->members()[0]['id']);
        $this->api->post('/api/me/invitations/'.$invitation.'/accept');
        self::assertLessThan(300, $this->api->client->getResponse()->getStatusCode(), $this->api->content());

        // Il anime l'activité, mais n'accède pas aux inscrits de la séance déjà placée (PROP-14).
        $this->api->get('/api/activities/'.$activity);
        self::assertStatus(200, $this->api);
        $this->api->get('/api/sessions/'.$this->id('sessionA').'/attendees');
        self::assertStatus(404, $this->api);

        $request = $this->api->dbString("SELECT id FROM activity_update_request WHERE host_id = :host AND kind = 'host_added' AND status = 'open'", ['host' => $guest->getId()->toRfc4122()]);
        $this->actor(Actor::GE)->post('/api/activity-update-requests/'.$request.'/accept');
        self::assertStatus(200, $this->api);
        self::assertSame($guest->getDisplayName(), $this->api->json()['hostDisplayName']);

        $this->api->as($guest)->get('/api/sessions/'.$this->id('sessionA').'/attendees');
        self::assertStatus(200, $this->api);

        // Son retrait est immédiat, y compris sur la séance (SEC-11).
        $row = $this->api->dbString('SELECT id FROM activity_host WHERE activity_id = :a AND user_id = :u', ['a' => $activity, 'u' => $guest->getId()->toRfc4122()]);
        $this->actor(Actor::AN)->delete('/api/activity-hosts/'.$row);
        self::assertStatus(204, $this->api);
        $this->api->as($guest)->get('/api/sessions/'.$this->id('sessionA').'/attendees');
        self::assertStatus(404, $this->api);
    }

    public function testNobodyInvitesACoHostToAnOrganizationOrForeignActivity(): void
    {
        foreach (['organizationActivityA' => Actor::GE, 'activityOtherA' => Actor::AN, 'activityB' => Actor::AN] as $activity => $actor) {
            $this->actor($actor)->post('/api/invitations', ['type' => CoHostInvitationType::CODE, 'targetId' => $this->id($activity), 'email' => 'x@example.test']);
            self::assertStatus(404, $this->api, $activity);
        }
    }

    public function testTheLastHostCannotBeRemoved(): void
    {
        $this->api->as($this->user('HostB'))->delete('/api/activity-hosts/'.$this->id('activityHostB'));
        self::assertConflict($this->api, 'last_host');
    }

    public function testAnActivityInUseIsNotDeletedAndSaysWhy(): void
    {
        $this->actor(Actor::AN)->delete('/api/activities/'.$this->id('activityA'));
        self::assertConflict($this->api, 'has_dependents');
        self::assertSame(['proposal', 'sessions'], array_column(self::rows($this->api->json()['blockers']), 'code'));
        self::assertSame(0, $this->api->json()['hiddenCount']);

        // Une proposition retirée ne bloque plus rien.
        $proposal = $this->id('proposalPendingA');
        $this->actor(Actor::AN_PENDING)->post('/api/me/proposals/'.$proposal.'/withdraw', ['version' => 1]);
        self::assertStatus(200, $this->api);
        $this->api->delete('/api/activities/'.$this->id('activityPendingA'));
        self::assertStatus(204, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM proposal WHERE id = :id', ['id' => $proposal]));
    }

    public function testAChangeOfPublicContentWaitsForValidation(): void
    {
        $title = fn (): string => $this->api->dbString('SELECT title FROM session WHERE id = :id', ['id' => $this->id('sessionA')]);
        $before = $title();
        $body = ['name' => 'Titre revu', 'type' => 'workshop', 'description' => '<p>Autre</p>', 'version' => 1];
        $this->actor(Actor::AN)->put('/api/activities/'.$this->id('activityA'), $body);
        self::assertStatus(200, $this->api);
        self::assertSame($before, $title());

        // La demande ouverte précédente est remplacée : l'ancienne ne peut plus être acceptée.
        $this->actor(Actor::GE)->post('/api/activity-update-requests/'.$this->id('activityUpdateRequestA').'/accept');
        self::assertStatus(404, $this->api);
        $request = $this->api->dbString("SELECT id FROM activity_update_request WHERE activity_id = :a AND kind = 'content' AND status = 'open'", ['a' => $this->id('activityA')]);
        $this->api->post('/api/activity-update-requests/'.$request.'/accept');
        self::assertStatus(200, $this->api);
        self::assertSame('Titre revu', $title());
        self::assertSame('accepted', $this->api->json()['status']);
        self::assertContains('activity.update.accepted', $this->auditActions('eventA'));
        $this->api->post('/api/activity-update-requests/'.$request.'/decline');
        self::assertConflict($this->api, 'invalid_state');

        // Un champ jamais publié n'ouvre pas de demande.
        $this->actor(Actor::AN)->put('/api/activities/'.$this->id('activityA'), ['version' => 2, 'specialNeeds' => 'Prise électrique'] + $body);
        self::assertStatus(200, $this->api);
        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM activity_update_request WHERE activity_id = :a AND kind = 'content' AND status = 'open'", ['a' => $this->id('activityA')]));
        $this->api->put('/api/activities/'.$this->id('activityA'), $body);
        self::assertConflict($this->api, 'stale_object');
        self::assertSame(3, $this->api->json()['currentVersion']);
    }

    public function testTheOtherAssociationIsOutOfReach(): void
    {
        $this->actor(Actor::GE)->post('/api/activity-update-requests/'.$this->id('activityUpdateRequestB').'/accept');
        self::assertStatus(404, $this->api);
        $this->actor(Actor::GE_OTHER_VENUE)->post('/api/activity-update-requests/'.$this->id('activityUpdateRequestA').'/accept');
        self::assertStatus(404, $this->api);
        $this->api->post('/api/activity-update-requests/'.$this->id('activityUpdateRequestB').'/accept');
        self::assertStatus(200, $this->api);
    }

    public function testASoleHostOfAPlacedActivityCannotDeleteTheirAccount(): void
    {
        $deletion = Services::get(static::getContainer(), AccountDeletion::class);
        self::assertNotSame([], $deletion->blockers($this->user('HostB')));
        self::assertSame([], $deletion->blockers($this->user(Actor::AN_PENDING)));

        $this->actor(Actor::AN_PENDING)->post('/api/me/data-export');
        self::assertStatus(200, $this->api);
        self::assertStringContainsString('Jeu refusé', $this->api->content());
        $this->api->post('/api/me/delete');
        self::assertStatus(204, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM activity WHERE id IN (:a, :b)', ['a' => $this->id('activityPendingA'), 'b' => $this->id('activityDeclinedA')]));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM proposal WHERE id = :id', ['id' => $this->id('proposalPendingA')]));
    }
}
