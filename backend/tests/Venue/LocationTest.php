<?php

declare(strict_types=1);

namespace App\Tests\Venue;

use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\TimeSlot;
use App\Tests\Security\Matrix\Actor;

/**
 * LIEU-04 à LIEU-06, LIEU-10 : agencement étage → salle → stand.
 */
final class LocationTest extends VenueApiTestCase
{
    public function testLocationsAreListedFlatInLayoutOrder(): void
    {
        $this->actor()->get('/api/venues/'.$this->id('venueA').'/locations');
        self::assertStatus(200, $this->api);
        $locations = $this->rows();
        self::assertSame(['Rez-de-chaussée', 'Salle Ada', 'Stand 1', 'Stand 2 (fermé)', 'Salle Grace', 'Réserve', 'Salle Hedy'], array_column($locations, 'name'));
        self::assertSame(['floor', 'room', 'booth', 'booth', 'room', 'room', 'room'], array_column($locations, 'type'));
        self::assertArrayNotHasKey('parentId', $locations[0]);
        self::assertSame($this->id('locationFloorA'), $locations[1]['parentId']);
        self::assertSame(30, $locations[1]['capacity']);
        self::assertFalse($locations[3]['active']);
    }

    public function testCreateAppendsAmongSiblings(): void
    {
        $uri = '/api/venues/'.$this->id('venueA').'/locations';

        $this->actor()->post($uri, ['type' => 'floor', 'name' => 'Étage 1']);
        self::assertStatus(201, $this->api);
        $floor = $this->api->json();
        self::assertSame([1, true, 1, []], [$floor['position'], $floor['active'], $floor['version'], $floor['equipment']]);

        $this->api->post($uri, ['type' => 'room', 'name' => 'Salle Katherine', 'parentId' => $this->id('locationFloorA')]);
        self::assertStatus(201, $this->api);
        self::assertSame(4, $this->api->json()['position']);

        $this->api->post($uri, ['type' => 'booth', 'name' => 'Stand 3', 'parentId' => $this->id('locationRoomA')]);
        self::assertStatus(201, $this->api);
        self::assertSame(2, $this->api->json()['position']);
    }

    public function testCreateEnforcesTheHierarchy(): void
    {
        $uri = '/api/venues/'.$this->id('venueA').'/locations';

        $this->actor()->post($uri, ['type' => 'floor', 'name' => 'Étage', 'parentId' => $this->id('locationFloorA')]);
        self::assertViolation($this->api, 'parentId', 'location.parent_forbidden');
        $this->api->post($uri, ['type' => 'room', 'name' => 'Salle']);
        self::assertViolation($this->api, 'parentId', 'location.parent_required');
        $this->api->post($uri, ['type' => 'room', 'name' => 'Salle', 'parentId' => $this->id('locationRoomA')]);
        self::assertViolation($this->api, 'parentId', 'location.parent_wrong_type');
        $this->api->post($uri, ['type' => 'booth', 'name' => 'Stand', 'parentId' => $this->id('locationFloorA')]);
        self::assertViolation($this->api, 'parentId', 'location.parent_wrong_type');
        // SEC-07 : un parent d'un autre lieu se confond avec un parent inconnu.
        $this->api->post($uri, ['type' => 'room', 'name' => 'Salle', 'parentId' => $this->id('locationFloorB')]);
        self::assertViolation($this->api, 'parentId', 'location.parent_not_found');
        $this->api->post($uri, ['type' => 'room', 'name' => 'Salle', 'parentId' => '01900000-0000-7000-8000-000000000000']);
        self::assertViolation($this->api, 'parentId', 'location.parent_not_found');
    }

    public function testUpdateReplacesSettingsAndEquipment(): void
    {
        $uri = '/api/locations/'.$this->id('locationRoomA');
        $this->actor()->put($uri, ['name' => 'Salle Ada Lovelace', 'capacity' => 80, 'accessibilityNotes' => '', 'equipment' => [['name' => 'Chaises', 'quantity' => 80], ['name' => 'Vidéoprojecteur']], 'version' => 1]);
        self::assertStatus(200, $this->api);
        $room = $this->api->json();
        self::assertSame(['Salle Ada Lovelace', 80, 2], [$room['name'], $room['capacity'], $room['version']]);
        self::assertArrayNotHasKey('accessibilityNotes', $room);
        $equipment = array_column(self::items($room['equipment']), 'quantity', 'name');
        self::assertSame(['Chaises' => 80, 'Vidéoprojecteur' => 1], $equipment);

        // Version périmée, même si seul le matériel change.
        $this->api->put($uri, ['name' => 'Salle Ada Lovelace', 'equipment' => [], 'version' => 1]);
        self::assertConflict($this->api, 'stale_object');
        self::assertSame(2, $this->api->json()['currentVersion']);
        self::assertSame(2, $this->api->dbInt('SELECT COUNT(*) FROM location_equipment WHERE location_id = :id', ['id' => $this->id('locationRoomA')]));

        $this->api->put($uri, ['name' => 'Salle Ada', 'equipment' => [['name' => 'Tables'], ['name' => ' tables ']], 'version' => 2]);
        self::assertViolation($this->api, 'equipment[1].name', 'equipment.duplicate_name');
    }

    public function testMoveReordersSiblings(): void
    {
        // « Salle Hedy » (rang 3) passe en tête de l'étage.
        $this->actor()->post('/api/locations/'.$this->id('locationUnplacedA').'/move', ['position' => 0, 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame([0, 2], [$this->api->json()['position'], $this->api->json()['version']]);

        $this->api->get('/api/venues/'.$this->id('venueA').'/locations');
        $rooms = array_values(array_filter($this->rows(), static fn (array $l): bool => 'room' === $l['type']));
        self::assertSame(['Salle Hedy', 'Salle Ada', 'Salle Grace', 'Réserve'], array_column($rooms, 'name'));
        self::assertSame([0, 1, 2, 3], array_column($rooms, 'position'));
        // Les frères décalés ne changent pas de version : leur propre modification reste possible.
        self::assertSame(1, $rooms[1]['version']);

        // Un rang au-delà de la fin place en dernier.
        $this->api->post('/api/locations/'.$this->id('locationUnplacedA').'/move', ['position' => 99, 'version' => 2]);
        self::assertSame(3, $this->api->json()['position']);

        $this->api->post('/api/locations/'.$this->id('locationUnplacedA').'/move', ['position' => 0, 'version' => 2]);
        self::assertConflict($this->api, 'stale_object');
    }

    public function testMoveToAnotherParentOfTheSameVenue(): void
    {
        // Le stand 1 de la salle Ada part dans la salle Grace.
        $this->actor()->post('/api/locations/'.$this->id('locationBoothA').'/move', ['position' => 0, 'parentId' => $this->id('locationFreeA'), 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame($this->id('locationFreeA'), $this->api->json()['parentId']);
        // L'ancien frère remonte au premier rang.
        self::assertSame(0, $this->api->dbInt('SELECT position FROM location WHERE id = :id', ['id' => $this->id('locationInactiveA')]));

        // Vers un parent du mauvais type, ou d'un autre lieu : refusé.
        $this->api->post('/api/locations/'.$this->id('locationBoothA').'/move', ['position' => 0, 'parentId' => $this->id('locationFloorA'), 'version' => 2]);
        self::assertViolation($this->api, 'parentId', 'location.parent_wrong_type');
        $this->api->post('/api/locations/'.$this->id('locationBoothA').'/move', ['position' => 0, 'parentId' => $this->id('locationRoomB'), 'version' => 2]);
        self::assertViolation($this->api, 'parentId', 'location.parent_not_found');
        // Un étage n'a pas de parent.
        $this->api->post('/api/locations/'.$this->id('locationFloorA').'/move', ['position' => 0, 'parentId' => $this->id('locationRoomA'), 'version' => 1]);
        self::assertViolation($this->api, 'parentId', 'location.parent_forbidden');
    }

    public function testMoveIsRefusedWhenItMakesTimeSlotsOverlap(): void
    {
        // PROG-R2 : un créneau sur le stand et un créneau sur la salle de destination, aux mêmes heures.
        $this->slot('locationBoothA', '2027-06-05 10:00', '2027-06-05 12:00');
        $this->slot('locationFreeA', '2027-06-05 11:00', '2027-06-05 13:00');

        $this->actor()->post('/api/locations/'.$this->id('locationBoothA').'/move', ['position' => 0, 'parentId' => $this->id('locationFreeA'), 'version' => 1]);
        self::assertConflict($this->api, 'slot_overlap');
        // GL ne gère pas l'évènement : les créneaux en cause sont comptés, pas décrits (SEC-21).
        self::assertSame([], $this->rows('blockers'));
        self::assertSame(2, $this->api->json()['hiddenCount']);
        self::assertSame($this->id('locationRoomA'), $this->api->dbString('SELECT parent_id FROM location WHERE id = :id', ['id' => $this->id('locationBoothA')]));

        // Réordonner dans la même salle reste possible.
        $this->api->post('/api/locations/'.$this->id('locationBoothA').'/move', ['position' => 1, 'version' => 1]);
        self::assertStatus(200, $this->api);
    }

    public function testDeactivateThenActivate(): void
    {
        $uri = '/api/locations/'.$this->id('locationRoomA');
        $this->actor()->post($uri.'/deactivate', ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame([false, 2], [$this->api->json()['active'], $this->api->json()['version']]);

        $this->api->post($uri.'/activate', ['version' => 1]);
        self::assertConflict($this->api, 'stale_object');
        $this->api->post($uri.'/activate', ['version' => 2]);
        self::assertSame([true, 3], [$this->api->json()['active'], $this->api->json()['version']]);
    }

    public function testDeleteUnusedLocationWithItsChildren(): void
    {
        $this->actor()->post('/api/venues/'.$this->id('venueA').'/locations', ['type' => 'booth', 'name' => 'Stand de réserve', 'parentId' => $this->id('locationUnusedA')]);
        $boothId = $this->api->string('id');

        $this->api->delete('/api/locations/'.$this->id('locationUnusedA'));
        self::assertStatus(204, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM location WHERE id IN (:a, :b)', ['a' => $boothId, 'b' => $this->id('locationUnusedA')]));
        // Les frères suivants sont renumérotés sans trou.
        self::assertSame(2, $this->api->dbInt('SELECT position FROM location WHERE id = :id', ['id' => $this->id('locationUnplacedA')]));
    }

    public function testDeleteIsRefusedWhileTheLocationOrAChildIsUsed(): void
    {
        // La salle Ada est sur le plan A ; son stand aussi.
        $this->actor()->delete('/api/locations/'.$this->id('locationRoomA'));
        self::assertConflict($this->api, 'has_dependents');
        $problem = $this->api->json();
        self::assertFalse($problem['archivedOnly']);
        self::assertContains('map_element', array_column(self::items($problem['blockers']), 'code'));
        self::assertContains($this->id('mapA'), array_column(self::items($problem['blockers']), 'objectId'));
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM location WHERE id = :id', ['id' => $this->id('locationRoomA')]));

        // L'étage hérite des usages de ses descendants.
        $this->api->delete('/api/locations/'.$this->id('locationFloorA'));
        self::assertConflict($this->api, 'has_dependents');
    }

    public function testDeleteIsRefusedForATimeSlotAndSaysWhenOnlyArchivedEventsRemain(): void
    {
        $this->slot('locationUnusedA', '2027-06-05 10:00', '2027-06-05 12:00');

        $this->actor()->delete('/api/locations/'.$this->id('locationUnusedA'));
        self::assertConflict($this->api, 'has_dependents');
        self::assertFalse($this->api->json()['archivedOnly']);

        // L'évènement est archivé : l'emplacement ne se supprime toujours pas, l'interface propose de le désactiver.
        $this->api->em()->getConnection()->update('event', ['status' => EventStatus::Archived->value], ['id' => $this->id('eventA')]);
        $this->api->em()->clear();
        $this->actor()->delete('/api/locations/'.$this->id('locationUnusedA'));
        self::assertConflict($this->api, 'has_dependents');
        self::assertTrue($this->api->json()['archivedOnly']);
    }

    public function testAnotherVenueManagerCannotTouchTheLayout(): void
    {
        $this->actor(Actor::GL_OTHER)->put('/api/locations/'.$this->id('locationRoomA'), ['name' => 'Piratée', 'equipment' => [], 'version' => 1]);
        self::assertStatus(404, $this->api);
        $this->api->post('/api/venues/'.$this->id('venueA').'/locations', ['type' => 'floor', 'name' => 'Étage pirate']);
        self::assertStatus(404, $this->api);
        self::assertSame('Salle Ada', $this->api->dbString('SELECT name FROM location WHERE id = :id', ['id' => $this->id('locationRoomA')]));
    }

    private function slot(string $location, string $from, string $to): void
    {
        $event = $this->api->em()->find(Event::class, $this->id('eventA'));
        $place = $this->api->em()->find(Location::class, $this->id($location));
        \assert($event instanceof Event && $place instanceof Location);
        $utc = new \DateTimeZone('UTC');
        $this->api->em()->persist(new TimeSlot($event, $place, new \DateTimeImmutable($from, $utc), new \DateTimeImmutable($to, $utc)));
        $this->api->em()->flush();
    }
}
