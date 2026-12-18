<?php

declare(strict_types=1);

namespace App\Tests\Venue;

use App\Entity\Enum\EventStatus;
use App\Tests\Security\Matrix\Actor;

/**
 * LIEU-01 à LIEU-03, LIEU-08, LIEU-09, LIEU-11, INST-06 : lieux, duplication, suppression, lectures bornées.
 */
final class VenueTest extends VenueApiTestCase
{
    public function testMyVenuesListsOnlyVenuesIManage(): void
    {
        $this->actor()->get('/api/venues');
        self::assertStatus(200, $this->api);
        $names = array_column($this->rows(), 'name');
        sort($names);
        self::assertSame(['Annexe A', 'Maison des associations A'], $names);

        $this->actor(Actor::ORGANIZER)->get('/api/venues');
        self::assertSame([], $this->rows());
    }

    public function testAllVenuesIsForSuperAdministratorsOnly(): void
    {
        $this->actor()->get('/api/venues?all=true');
        self::assertStatus(403, $this->api);

        $this->actor(Actor::SA_NO_TOTP)->get('/api/venues?all=true');
        self::assertStatus(403, $this->api);

        $this->actor(Actor::SA)->get('/api/venues?all=true');
        self::assertStatus(200, $this->api);
        self::assertCount(4, $this->rows());
        self::assertArrayHasKey('activeManagerCount', $this->rows()[0]);
        $this->actor()->get('/api/venues');
        self::assertArrayNotHasKey('activeManagerCount', $this->rows()[0], 'Supervision seulement (annexe B).');
    }

    public function testVenueCarriesCountsAndOptionalFields(): void
    {
        $this->actor()->get('/api/venues/'.$this->id('venueA'));
        self::assertStatus(200, $this->api);
        $venue = $this->api->json();
        self::assertSame(7, $venue['locationCount']);
        self::assertSame($this->api->dbInt('SELECT COUNT(*) FROM event WHERE venue_id = :id', ['id' => $this->id('venueA')]), $venue['eventCount']);
        self::assertGreaterThanOrEqual(2, $venue['eventCount']);
        self::assertSame(1, $venue['version']);
        self::assertSame('Ville A', $venue['city']);
        self::assertSame('Rampe côté cour, ascenseur', $venue['accessibilityInfo']);
    }

    public function testCreateVenueMakesTheAuthorItsManager(): void
    {
        $this->actor(Actor::AD)->post('/api/venues', ['name' => '  Halle aux grains ', 'address' => '2 place du Marché', 'city' => '']);
        self::assertStatus(201, $this->api);
        $venue = $this->api->json();
        self::assertSame('Halle aux grains', $venue['name']);
        self::assertArrayNotHasKey('city', $venue);
        self::assertSame(1, $venue['version']);

        $this->api->get('/api/venues/'.self::s($venue['id']).'/managers');
        self::assertSame([$this->user(Actor::AD)->getEmail()], array_column($this->rows(), 'email'));
        self::assertCount(1, $this->audit('venue.created'));
        self::assertSame($venue['id'], $this->audit('venue.created')[0]['object_id']);
    }

    public function testCreateVenueIsRefusedToAVenueManagerWithoutTheAdminRole(): void
    {
        $this->actor()->post('/api/venues', ['name' => 'Halle', 'address' => '2 place du Marché']);
        self::assertStatus(403, $this->api);
    }

    public function testCreateVenueValidation(): void
    {
        $this->actor(Actor::AD)->post('/api/venues', ['name' => '', 'address' => '']);
        self::assertStatus(422, $this->api);
    }

    public function testUpdateVenueChecksTheVersion(): void
    {
        $uri = '/api/venues/'.$this->id('venueA');
        $payload = ['name' => 'Lieu A rénové', 'address' => '1 rue Neuve', 'city' => 'Ville A', 'contactDetails' => '', 'accessInfo' => 'Métro', 'version' => 1];

        $this->actor()->put($uri, $payload);
        self::assertStatus(200, $this->api);
        $venue = $this->api->json();
        self::assertSame(['Lieu A rénové', '1 rue Neuve', 2], [$venue['name'], $venue['address'], $venue['version']]);
        self::assertArrayNotHasKey('contactDetails', $venue);
        self::assertArrayNotHasKey('accessibilityInfo', $venue);

        // Même version envoyée une seconde fois : l'objet a changé entre-temps.
        $this->actor(Actor::AD_GL)->put($uri, ['name' => 'Autre nom'] + $payload);
        self::assertConflict($this->api, 'stale_object');
        self::assertSame(2, $this->api->json()['currentVersion']);
        self::assertSame('Lieu A rénové', $this->api->dbString('SELECT name FROM venue WHERE id = :id', ['id' => $this->id('venueA')]));
    }

    public function testDuplicateVenueCopiesLayoutAndMapsAsDrafts(): void
    {
        $this->actor(Actor::AD_GL)->post('/api/venues/'.$this->id('venueA').'/duplicate', ['name' => 'Lieu A (copie)']);
        self::assertStatus(201, $this->api);
        $copy = $this->api->json();
        self::assertSame(['Lieu A (copie)', 7, 0, 1], [$copy['name'], $copy['locationCount'], $copy['eventCount'], $copy['version']]);
        self::assertSame('Ville A', $copy['city']);

        // L'auteur est seul gestionnaire ; aucun organisateur autorisé n'est repris.
        $this->api->get('/api/venues/'.self::s($copy['id']).'/managers');
        self::assertSame([$this->user(Actor::AD_GL)->getEmail()], array_column($this->rows(), 'email'));
        $this->api->get('/api/venues/'.self::s($copy['id']).'/authorized-organizers');
        self::assertSame([], $this->rows());

        // Agencement : mêmes noms, mêmes réglages, nouveaux identifiants.
        $this->api->get('/api/venues/'.self::s($copy['id']).'/locations');
        $locations = $this->rows();
        self::assertSame(['Rez-de-chaussée', 'Salle Ada', 'Stand 1', 'Stand 2 (fermé)', 'Salle Grace', 'Réserve', 'Salle Hedy'], array_column($locations, 'name'));
        self::assertNotContains($this->id('locationRoomA'), array_column($locations, 'id'));
        self::assertSame($locations[0]['id'], $locations[1]['parentId']);
        self::assertSame(30, $locations[1]['capacity']);
        self::assertSame([['name' => 'Tables', 'quantity' => 4]], array_map(static fn (array $e): array => ['name' => $e['name'], 'quantity' => $e['quantity']], self::items($locations[1]['equipment'])));
        self::assertFalse($locations[3]['active']);

        // Plans : tous en brouillon, éléments et numéros repris, image copiée (fichier distinct, appartenant à la copie).
        $this->api->get('/api/venues/'.self::s($copy['id']).'/maps');
        $maps = $this->rows();
        self::assertSame(['Plan général A', 'Plan de la salle Ada (brouillon)', 'Plan de secours'], array_column($maps, 'name'));
        self::assertSame([false, false, false], array_column($maps, 'published'));
        self::assertSame(2, $maps[0]['elementCount']);
        self::assertNotSame($this->id('mapImageA'), $maps[0]['imageId']);
        self::assertSame($locations[0]['id'], $maps[0]['subjectLocationId']);

        $this->api->get('/api/maps/'.self::s($maps[0]['id']).'/elements');
        $elements = $this->rows();
        self::assertSame([3, 7], array_column($elements, 'number'));
        self::assertSame($locations[1]['id'], $elements[0]['locationId']);

        $this->api->download('/api/files/'.self::s($maps[0]['imageId']));
        self::assertStatus(200, $this->api);

        // Le lieu d'origine est intact.
        $this->api->get('/api/venues/'.$this->id('venueA'));
        self::assertSame(1, $this->api->json()['version']);
    }

    public function testDuplicateVenueNeedsTheAdminRoleAndTheManagerRole(): void
    {
        // Gestionnaire du lieu sans le rôle d'administrateur d'instance.
        $this->actor()->post('/api/venues/'.$this->id('venueA').'/duplicate', ['name' => 'Copie']);
        self::assertStatus(404, $this->api);
        // Administrateur d'instance qui ne gère pas le lieu.
        $this->actor(Actor::AD)->post('/api/venues/'.$this->id('venueA').'/duplicate', ['name' => 'Copie']);
        self::assertStatus(404, $this->api);
    }

    public function testDeleteVenueIsRefusedWhileItHostsAnEvent(): void
    {
        $this->actor()->delete('/api/venues/'.$this->id('venueA'));
        self::assertConflict($this->api, 'has_dependents');
        $problem = $this->api->json();
        // GL ne gère aucun de ces évènements : le publié est nommé, le brouillon ne l'est pas (SEC-21).
        $labels = array_column(self::items($problem['blockers']), 'label');
        self::assertContains('Festival A', $labels);
        self::assertNotContains('Rencontres A (brouillon)', $labels);
        self::assertGreaterThanOrEqual(1, $problem['hiddenCount']);
        foreach (self::items($problem['blockers']) as $blocker) {
            self::assertSame('event', $blocker['objectType']);
            self::assertNull($blocker['objectId']);
        }
        self::assertSame($this->api->dbInt('SELECT COUNT(*) FROM event WHERE venue_id = :id', ['id' => $this->id('venueA')]), \count($labels) + self::int($problem['hiddenCount']));
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM venue WHERE id = :id', ['id' => $this->id('venueA')]));
    }

    public function testDeleteVenueRemovesEverythingItOwns(): void
    {
        // Lieu sans évènement, avec agencement, plan, fichier et invitation en attente.
        $this->actor(Actor::AD_GL)->post('/api/venues/'.$this->id('venueA').'/duplicate', ['name' => 'À supprimer']);
        $venueId = $this->api->string('id');
        $this->api->get('/api/venues/'.$venueId.'/maps');
        $imageId = self::s($this->rows()[0]['imageId']);
        $storageName = $this->api->dbString('SELECT storage_name FROM stored_file WHERE id = :id', ['id' => $imageId]);
        $this->api->post('/api/invitations', ['type' => 'venue_authorized_organizer', 'targetId' => $venueId, 'email' => 'future@example.test']);
        self::assertStatus(202, $this->api);

        $this->api->delete('/api/venues/'.$venueId);
        self::assertStatus(204, $this->api);

        foreach (['venue' => 'id', 'location' => 'venue_id', 'venue_map' => 'venue_id', 'stored_file' => 'venue_id', 'venue_manager' => 'venue_id'] as $table => $column) {
            self::assertSame(0, $this->api->dbInt(\sprintf('SELECT COUNT(*) FROM %s WHERE %s = :id', $table, $column), ['id' => $venueId]), $table);
        }
        self::assertFileDoesNotExist(self::storagePath($storageName));
        self::assertCount(1, $this->audit('venue.deleted'));
        $this->api->get('/api/venues/'.$venueId);
        self::assertStatus(404, $this->api);
    }

    public function testOrganizableVenuesAreThoseIManageOrAmAuthorizedOn(): void
    {
        $this->actor(Actor::ORGANIZER)->get('/api/organizable-venues');
        self::assertStatus(200, $this->api);
        $names = array_column($this->rows(), 'name');
        sort($names);
        self::assertSame(['Annexe A', 'Maison des associations A'], $names);
        // Représentation bornée : ni coordonnées de contact, ni version.
        self::assertArrayNotHasKey('contactDetails', $this->rows()[0]);
        self::assertArrayNotHasKey('version', $this->rows()[0]);

        $this->actor(Actor::GE)->get('/api/organizable-venues');
        self::assertSame([], $this->rows());

        $this->actor(Actor::SA)->get('/api/organizable-venues');
        self::assertCount(4, $this->rows());
    }

    public function testOverviewIsBoundedForOrganizersAndEventManagers(): void
    {
        foreach ([Actor::ORGANIZER, Actor::GE, Actor::GL] as $actor) {
            $this->actor($actor)->get('/api/venues/'.$this->id('venueA').'/overview');
            self::assertStatus(200, $this->api, $actor);
            $overview = $this->api->json();
            self::assertSame('Maison des associations A', $overview['name']);
            self::assertSame('Tram B, arrêt Paix', $overview['accessInfo']);
            self::assertArrayNotHasKey('contactDetails', $overview);
        }
        $this->actor(Actor::GE_OTHER_VENUE)->get('/api/venues/'.$this->id('venueA').'/overview');
        self::assertStatus(404, $this->api);
    }

    public function testHostedEventsHideWhatTheVenueManagerMayNotRead(): void
    {
        $this->actor()->get('/api/venues/'.$this->id('venueA').'/hosted-events');
        self::assertStatus(200, $this->api);
        $events = $this->rows();
        $published = array_values(array_filter($events, static fn (array $e): bool => 'Festival A' === ($e['name'] ?? null)));
        $hidden = array_values(array_filter($events, static fn (array $e): bool => false === $e['published']));
        self::assertCount(1, $published);
        self::assertTrue($published[0]['published']);
        self::assertFalse($published[0]['managed']);
        self::assertArrayNotHasKey('eventId', $published[0]);
        self::assertArrayHasKey('startsAt', $published[0]);
        self::assertNotContains('Rencontres A (brouillon)', array_column($events, 'name'));
        // Évènement non publié qu'il ne gère pas : aucune donnée, et un rang qui ne dit rien de ses dates.
        self::assertNotEmpty($hidden);
        self::assertSame($hidden, \array_slice($events, -\count($hidden)));
        foreach ($hidden as $row) {
            self::assertEquals(['managed' => false, 'published' => false], array_intersect_key($row, ['managed' => 1, 'published' => 1, 'name' => 1, 'eventId' => 1, 'startsAt' => 1, 'endsAt' => 1, 'timezone' => 1]));
        }
    }

    public function testHostedEventsGiveTheIdentifierOfEventsTheManagerAlsoManages(): void
    {
        $em = $this->api->em();
        $event = $this->world->get('eventA2');
        \assert($event instanceof \App\Entity\Event);
        self::assertSame(EventStatus::Draft, $event->status);
        $em->persist(new \App\Entity\EventManager($event, $this->user(Actor::GL), $this->world->now()));
        $em->flush();

        $this->actor()->get('/api/venues/'.$this->id('venueA').'/hosted-events');
        $managed = array_values(array_filter($this->rows(), static fn (array $e): bool => true === $e['managed']));
        self::assertCount(1, $managed);
        self::assertSame($this->id('eventA2'), $managed[0]['eventId']);
        self::assertSame('Rencontres A (brouillon)', $managed[0]['name']);
    }

    private static function storagePath(string $storageName): string
    {
        return static::getContainer()->get(\App\Domain\File\FileStorage::class)->path($storageName);
    }
}
