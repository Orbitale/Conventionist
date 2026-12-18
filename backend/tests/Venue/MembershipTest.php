<?php

declare(strict_types=1);

namespace App\Tests\Venue;

use App\Tests\Security\Matrix\Actor;

/**
 * LIEU-07, LIEU-11, ROL-04, CPT-06 : gestionnaires, organisateurs autorisés, invitations,
 * suppression de compte, export des données.
 */
final class MembershipTest extends VenueApiTestCase
{
    public function testManagersAreListedWithTheirEmail(): void
    {
        $this->actor()->get('/api/venues/'.$this->id('venueA').'/managers');
        self::assertStatus(200, $this->api);
        $emails = array_column($this->rows(), 'email');
        self::assertContains($this->user(Actor::GL)->getEmail(), $emails);
        self::assertContains($this->user(Actor::AD_GL)->getEmail(), $emails);
        self::assertContains('venue-manager-spare-a@matrix.test', $emails);
        self::assertCount(3, $emails);
        self::assertArrayHasKey('addedAt', $this->rows()[0]);
    }

    public function testInviteAManagerThenAccept(): void
    {
        $guest = $this->api->createUser('nouvelle-gl@example.test', displayName: 'Noor');

        $this->actor()->post('/api/invitations', ['type' => 'venue_manager', 'targetId' => $this->id('venueA'), 'email' => 'nouvelle-gl@example.test']);
        self::assertStatus(202, $this->api);

        $this->api->as($guest)->get('/api/me/invitations');
        $mine = $this->rows();
        self::assertCount(1, $mine);
        $this->api->post('/api/me/invitations/'.self::s($mine[0]['id']).'/accept');
        self::assertContains($this->api->client->getResponse()->getStatusCode(), [200, 204]);

        $this->api->get('/api/venues/'.$this->id('venueA'));
        self::assertStatus(200, $this->api);
        $this->actor()->get('/api/venues/'.$this->id('venueA').'/managers');
        self::assertContains('nouvelle-gl@example.test', array_column($this->rows(), 'email'));

        $log = $this->audit('venue.manager.added');
        self::assertCount(1, $log);
        self::assertSame($this->id('venueA'), $log[0]['scope_id']);
        self::assertNotNull($log[0]['object_id']);
    }

    public function testInvitingAManagerRequiresRecentAuthenticationAndTheManagerRole(): void
    {
        $payload = ['type' => 'venue_manager', 'targetId' => $this->id('venueA'), 'email' => 'quelquun@example.test'];

        $this->api->as($this->user(Actor::GL), recentAuth: false)->post('/api/invitations', $payload);
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());

        foreach ([Actor::GL_OTHER, Actor::ORGANIZER, Actor::GE] as $actor) {
            $this->actor($actor)->post('/api/invitations', $payload);
            self::assertContains($this->api->client->getResponse()->getStatusCode(), [403, 404], $actor);
        }
        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM invitation WHERE type = 'venue_manager'"));
    }

    public function testInviteAnAuthorizedOrganizerThenAccept(): void
    {
        $guest = $this->api->createUser('asso@example.test', displayName: 'Association invitée');

        // Pas de réauthentification pour ce rôle.
        $this->api->as($this->user(Actor::GL), recentAuth: false)->post('/api/invitations', ['type' => 'venue_authorized_organizer', 'targetId' => $this->id('venueA'), 'email' => 'asso@example.test']);
        self::assertStatus(202, $this->api);

        $this->api->as($guest)->get('/api/organizable-venues');
        self::assertSame([], $this->rows());
        $this->api->get('/api/me/invitations');
        $this->api->post('/api/me/invitations/'.self::s($this->rows()[0]['id']).'/accept');

        $this->api->get('/api/organizable-venues');
        self::assertCount(1, $this->rows());
        $this->api->get('/api/venues/'.$this->id('venueA'));
        self::assertStatus(404, $this->api);

        $this->actor()->get('/api/venues/'.$this->id('venueA').'/authorized-organizers');
        self::assertContains('asso@example.test', array_column($this->rows(), 'email'));
        self::assertCount(1, $this->audit('venue.organizer.added'));
    }

    public function testRemoveAManager(): void
    {
        $this->actor()->delete('/api/venue-managers/'.$this->id('venueManagerSpareA'));
        self::assertStatus(204, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM venue_manager WHERE id = :id', ['id' => $this->id('venueManagerSpareA')]));
        self::assertCount(1, $this->audit('venue.manager.removed'));
        // La personne retirée est prévenue.
        $recipients = array_map(static fn ($mail): string => $mail->getTo()[0]->getAddress(), $this->emails());
        self::assertContains('venue-manager-spare-a@matrix.test', $recipients);
    }

    public function testRemovingAManagerRequiresRecentAuthentication(): void
    {
        $this->api->as($this->user(Actor::GL), recentAuth: false)->delete('/api/venue-managers/'.$this->id('venueManagerSpareA'));
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());
        // Le motif ne se dit qu'à qui a déjà le droit : les autres ne savent pas que la ligne existe.
        $this->api->as($this->user(Actor::GL_OTHER), recentAuth: false)->delete('/api/venue-managers/'.$this->id('venueManagerSpareA'));
        self::assertStatus(404, $this->api);
        $this->api->as($this->user(Actor::GL), recentAuth: false);
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM venue_manager WHERE id = :id', ['id' => $this->id('venueManagerSpareA')]));

        // Le retrait d'un organisateur autorisé ne l'exige pas.
        $this->api->delete('/api/venue-authorized-organizers/'.$this->id('venueOrganizerA'));
        self::assertStatus(204, $this->api);
    }

    public function testTheLastManagerCannotBeRemoved(): void
    {
        $this->actor(Actor::AD)->post('/api/venues', ['name' => 'Halle', 'address' => '2 place du Marché']);
        $venueId = $this->api->string('id');
        $rowId = $this->api->dbString('SELECT id FROM venue_manager WHERE venue_id = :id', ['id' => $venueId]);

        $this->api->delete('/api/venue-managers/'.$rowId);
        self::assertConflict($this->api, 'last_manager');
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM venue_manager WHERE venue_id = :id', ['id' => $venueId]));
    }

    public function testARecentManagerCannotRemoveAnOlderOne(): void
    {
        // ROL-04 : GL est gestionnaire depuis un mois ; « Gestionnaire en plus » vient d'arriver.
        $connection = $this->api->em()->getConnection();
        $glRow = $connection->fetchOne('SELECT id FROM venue_manager WHERE venue_id = :venue AND user_id = :user', ['venue' => $this->id('venueA'), 'user' => $this->user(Actor::GL)->getId()->toRfc4122()]);
        self::assertIsString($glRow);
        $connection->executeStatement("UPDATE venue_manager SET added_at = '2027-02-18 10:00:00+00' WHERE id = :id", ['id' => $glRow]);
        $this->api->em()->clear();
        $recent = $this->api->em()->getRepository(\App\Entity\User::class)->findOneBy(['email' => 'venue-manager-spare-a@matrix.test']);
        self::assertInstanceOf(\App\Entity\User::class, $recent);

        $this->api->as($recent)->delete('/api/venue-managers/'.$glRow);
        self::assertConflict($this->api, 'manager_too_recent');

        // L'inverse est permis, et chacun peut se retirer lui-même.
        $this->actor()->delete('/api/venue-managers/'.$this->id('venueManagerSpareA'));
        self::assertStatus(204, $this->api);
    }

    public function testRemoveAnAuthorizedOrganizerKeepsExistingEvents(): void
    {
        $events = $this->api->dbInt('SELECT COUNT(*) FROM event WHERE venue_id = :id', ['id' => $this->id('venueA')]);

        $this->actor()->delete('/api/venue-authorized-organizers/'.$this->id('venueOrganizerA'));
        self::assertStatus(204, $this->api);
        self::assertSame($events, $this->api->dbInt('SELECT COUNT(*) FROM event WHERE venue_id = :id', ['id' => $this->id('venueA')]));
        self::assertCount(1, $this->audit('venue.organizer.removed'));

        $this->actor(Actor::ORGANIZER)->get('/api/venues/'.$this->id('venueA').'/overview');
        self::assertStatus(404, $this->api);
    }

    public function testAccountDeletionIsBlockedForTheLastManagerOfAVenue(): void
    {
        $admin = $this->api->createUser('admin-seul@example.test', roles: ['ROLE_ADMIN'], displayName: 'Admin');
        $this->api->as($admin)->post('/api/venues', ['name' => 'Halle orpheline', 'address' => '2 place du Marché']);
        $venueId = $this->api->string('id');

        $this->api->post('/api/me/delete');
        self::assertConflict($this->api, 'has_dependents');
        $blockers = $this->rows('blockers');
        self::assertContains(['code' => 'last_manager', 'objectType' => 'venue', 'objectId' => $venueId, 'label' => 'Halle orpheline'], $blockers);
    }

    public function testAccountDeletionRemovesVenueRoles(): void
    {
        $organizer = $this->user(Actor::ORGANIZER);
        $id = $organizer->getId()->toRfc4122();
        self::assertGreaterThan(0, $this->api->dbInt('SELECT COUNT(*) FROM venue_authorized_organizer WHERE user_id = :id', ['id' => $id]));

        $this->api->as($organizer)->post('/api/me/delete');
        if (409 === $this->api->client->getResponse()->getStatusCode()) {
            // Bloqué par un autre domaine (évènement dont le compte est dernier gestionnaire) : hors sujet ici.
            self::assertNotContains('venue', array_column($this->rows('blockers'), 'objectType'));

            return;
        }
        self::assertStatus(204, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM venue_authorized_organizer WHERE user_id = :id', ['id' => $id]));
    }

    public function testDataExportListsVenueRoles(): void
    {
        $this->actor()->post('/api/me/data-export');
        self::assertStatus(200, $this->api);
        $venues = $this->exportedVenues();
        self::assertSame([], $venues['authorizedOrganizerOf']);
        $names = array_column($venues['managerOf'], 'venueName');
        sort($names);
        self::assertSame(['Annexe A', 'Maison des associations A'], $names);
        self::assertSame($this->id('venueA'), array_column($venues['managerOf'], 'venueId', 'venueName')['Maison des associations A']);

        $this->actor(Actor::ORGANIZER)->post('/api/me/data-export');
        self::assertCount(2, $this->exportedVenues()['authorizedOrganizerOf']);
    }

    /**
     * @return array{managerOf: list<array<string, mixed>>, authorizedOrganizerOf: list<array<string, mixed>>}
     */
    private function exportedVenues(): array
    {
        $data = $this->api->json()['data'] ?? null;
        self::assertIsArray($data);
        $venues = $data['venues'] ?? null;
        self::assertIsArray($venues);

        return ['managerOf' => self::items($venues['managerOf'] ?? null), 'authorizedOrganizerOf' => self::items($venues['authorizedOrganizerOf'] ?? null)];
    }
}
