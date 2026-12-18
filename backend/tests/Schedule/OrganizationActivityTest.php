<?php

declare(strict_types=1);

namespace App\Tests\Schedule;

use App\Tests\Event\EventApiTestCase;
use App\Tests\Security\Matrix\Actor;

/**
 * Activités de l'organisation : création sur un créneau, animateur invité, copie figée suivie,
 * suppression (PROG-05, PROG-R6, ROL-04, RT-03).
 */
final class OrganizationActivityTest extends EventApiTestCase
{
    public function testCreateOnASlotAndInviteAHost(): void
    {
        $guest = $this->api->createUser('conteuse@matrix.test', displayName: 'Conteuse');
        $uri = '/api/time-slots/'.$this->id('timeSlotEmptyA').'/organization-session';
        $body = ['name' => 'Contes du soir', 'type' => 'other', 'description' => '<p>Contes<script>x</script></p>', 'audience' => 'Dès 6 ans', 'hostDisplayName' => 'Les conteurs', 'inviteHostEmail' => 'conteuse@matrix.test'];
        $this->actor()->post($uri, $body);
        self::assertStatus(201, $this->api);
        $session = $this->api->json();
        // PROG-06 : visible, sur inscription, inscriptions fermées.
        self::assertSame(['Contes du soir', '<p>Contes</p>', ['Les conteurs'], true, 'registration', false], [$session['title'], $session['description'], $session['hosts'], $session['visible'], $session['access'], $session['registrationsOpen']]);
        $this->actor()->post($uri, $body);
        self::assertConflict($this->api, 'slot_filled');

        // ROL-04 : aucun droit ni affichage avant l'acceptation.
        $sessionUri = '/api/sessions/'.self::str($session['id']).'/host-view';
        $this->api->as($guest)->get($sessionUri);
        self::assertStatus(404, $this->api);
        $this->api->as($guest)->get('/api/me/invitations');
        $invitation = $this->api->members()[0];
        self::assertSame('guest_host', $invitation['type']);
        $this->api->as($guest)->post('/api/me/invitations/'.self::str($invitation['id']).'/accept');
        self::assertTrue($this->api->client->getResponse()->isSuccessful());
        $this->api->as($guest)->get($sessionUri);
        self::assertStatus(200, $this->api);
        $this->api->anonymous()->get('/api/public/sessions/'.self::str($session['id']));
        self::assertSame(['Les conteurs', 'Conteuse'], $this->api->json()['hosts']);
    }

    public function testAnActivityHasTenHostsAtMost(): void
    {
        $activity = $this->id('organizationActivityUnusedA');
        $connection = $this->api->em()->getConnection();
        for ($i = 0; $i < 10; ++$i) {
            $host = $this->api->createUser('hote-'.$i.'@matrix.test');
            $connection->executeStatement('INSERT INTO activity_host (id, activity_id, user_id, added_at) VALUES (gen_random_uuid(), :activity, :user, now())', ['activity' => $activity, 'user' => $host->getId()->toRfc4122()]);
        }
        $guest = $this->api->createUser('onzieme@matrix.test');
        $this->actor()->post('/api/invitations', ['type' => 'guest_host', 'targetId' => $activity, 'email' => 'onzieme@matrix.test']);
        self::assertStatus(202, $this->api);
        $this->api->as($guest)->get('/api/me/invitations');
        $this->api->as($guest)->post('/api/me/invitations/'.self::str($this->api->members()[0]['id']).'/accept');
        self::assertConflict($this->api, 'host_limit');
        self::assertSame(10, $this->api->dbInt('SELECT COUNT(*) FROM activity_host WHERE activity_id = :id', ['id' => $activity]));
    }

    public function testOnlyActivitiesOfThisEventArePlaced(): void
    {
        $uri = '/api/time-slots/'.$this->id('timeSlotEmptyA').'/place-organization-activity';
        // SEC-07 : activité d'un autre évènement (même gérant ou non), activité d'animateur, inconnue.
        foreach ([$this->id('organizationActivityB'), $this->id('organizationActivityUnscheduledA'), $this->id('activityA'), '018f0000-0000-7000-8000-000000000000'] as $activity) {
            $this->actor()->post($uri, ['activityId' => $activity]);
            self::assertViolation($this->api, 'activityId', 'activity.unknown');
        }
        $this->actor()->post($uri, ['activityId' => $this->id('organizationActivityUnusedA')]);
        self::assertStatus(201, $this->api);
        self::assertSame('Loto de clôture', $this->api->json()['title']);
    }

    public function testUpcomingSessionsFollowTheUpdate(): void
    {
        $uri = '/api/organization-activities/'.$this->id('organizationActivityA');
        $body = ['name' => 'Grande ouverture', 'type' => 'talk', 'version' => 1, 'description' => '<p>Discours</p>', 'hostDisplayName' => 'La mairie'];
        $this->actor()->put($uri, ['version' => 4] + $body);
        self::assertConflict($this->api, 'stale_object');
        $this->actor()->put($uri, $body);
        self::assertStatus(200, $this->api);
        self::assertSame(['Grande ouverture', 2, 2], [$this->api->json()['name'], $this->api->json()['version'], $this->api->json()['sessionCount']]);

        $this->api->get('/api/sessions/'.$this->id('sessionOrganizationA'));
        self::assertSame(['Grande ouverture', 'talk', ['La mairie']], [$this->api->json()['title'], $this->api->json()['activityType'], $this->api->json()['hosts']]);
        // La séance annulée garde ce qui était affiché.
        $this->api->get('/api/sessions/'.$this->id('sessionCancelledA'));
        self::assertSame(['Concert annulé', ['L\'équipe du festival']], [$this->api->json()['title'], $this->api->json()['hosts']]);

        // Nom d'animateur vidé, puis remis.
        $this->actor()->put($uri, ['version' => 2, 'hostDisplayName' => null] + $body);
        $this->api->get('/api/sessions/'.$this->id('sessionOrganizationA'));
        self::assertSame([], $this->api->json()['hosts']);
        $this->actor()->put($uri, ['version' => 3, 'hostDisplayName' => 'La fanfare'] + $body);
        $this->api->get('/api/sessions/'.$this->id('sessionOrganizationA'));
        self::assertSame(['La fanfare'], $this->api->json()['hosts']);
    }

    public function testDeleteOnlyWithoutSession(): void
    {
        $this->actor()->delete('/api/organization-activities/'.$this->id('organizationActivityA'));
        self::assertConflict($this->api, 'has_dependents');
        self::assertSame(['sessions'], array_column(self::rows($this->api->json()['blockers']), 'code'));
        // L'activité d'un animateur n'est pas une activité de l'organisation.
        foreach (['organizationActivityB', 'activityA'] as $name) {
            $this->actor()->delete('/api/organization-activities/'.$this->id($name));
            self::assertStatus(404, $this->api, $name);
        }
        $this->actor()->delete('/api/organization-activities/'.$this->id('organizationActivityUnusedA'));
        self::assertStatus(204, $this->api);

        $this->actor()->get('/api/events/'.$this->id('eventA').'/organization-activities');
        self::assertSame(['Cérémonie d\'ouverture'], array_column($this->api->members(), 'name'));
        $this->actor(Actor::AN)->get('/api/events/'.$this->id('eventA').'/organization-activities');
        self::assertStatus(404, $this->api);
    }
}
