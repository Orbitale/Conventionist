<?php

declare(strict_types=1);

namespace App\Tests\Venue;

use App\Entity\Enum\EventStatus;
use App\Tests\Security\Matrix\Actor;

/**
 * PLAN-01 à PLAN-13 : plans, éléments, numéros, publication, lectures bornées et publiques.
 */
final class MapTest extends VenueApiTestCase
{
    private const array SQUARE = [['x' => 0.6, 'y' => 0.6], ['x' => 0.8, 'y' => 0.6], ['x' => 0.8, 'y' => 0.8], ['x' => 0.6, 'y' => 0.8]];

    public function testMapsAreListedInOrder(): void
    {
        $this->actor()->get('/api/venues/'.$this->id('venueA').'/maps');
        self::assertStatus(200, $this->api);
        $maps = $this->rows();
        self::assertSame(['Plan général A', 'Plan de la salle Ada (brouillon)', 'Plan de secours'], array_column($maps, 'name'));
        self::assertSame([true, false, true], array_column($maps, 'published'));
        self::assertSame([2, 0, 0], array_column($maps, 'elementCount'));
        self::assertSame([16, 16], [$maps[0]['imageWidth'], $maps[0]['imageHeight']]);
        self::assertSame($this->id('locationFloorA'), $maps[0]['subjectLocationId']);
    }

    public function testCreateMapStartsAsADraftAtTheEnd(): void
    {
        $uri = '/api/venues/'.$this->id('venueA').'/maps';
        $this->actor()->post($uri, ['name' => 'Étage 1', 'imageId' => $this->id('venueFileSpareA')]);
        self::assertStatus(201, $this->api);
        $map = $this->api->json();
        self::assertSame([false, 3, 0, 1], [$map['published'], $map['position'], $map['elementCount'], $map['version']]);
        self::assertArrayNotHasKey('subjectLocationId', $map);

        // SEC-07 : image d'un autre lieu, image inconnue, sujet d'un autre lieu.
        $this->api->post($uri, ['name' => 'Plan', 'imageId' => $this->id('mapImageB')]);
        self::assertViolation($this->api, 'imageId', 'map.image_not_found');
        $this->api->post($uri, ['name' => 'Plan', 'imageId' => '01900000-0000-7000-8000-000000000000']);
        self::assertViolation($this->api, 'imageId', 'map.image_not_found');
        $this->api->post($uri, ['name' => 'Plan', 'imageId' => $this->id('venueFileSpareA'), 'subjectLocationId' => $this->id('locationFloorB')]);
        self::assertViolation($this->api, 'subjectLocationId', 'map.subject_not_found');
    }

    public function testUpdateMapKeepsElementsAndForgetsTheReplacedImage(): void
    {
        $uri = '/api/maps/'.$this->id('mapA');
        $this->actor()->put($uri, ['name' => 'Plan général (2027)', 'imageId' => $this->id('venueFileSpareA'), 'version' => 1]);
        self::assertStatus(200, $this->api);
        $map = $this->api->json();
        self::assertSame(['Plan général (2027)', $this->id('venueFileSpareA'), 2, 2], [$map['name'], $map['imageId'], $map['elementCount'], $map['version']]);
        self::assertArrayNotHasKey('subjectLocationId', $map);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM stored_file WHERE id = :id', ['id' => $this->id('mapImageA')]));

        $this->api->put($uri, ['name' => 'Autre', 'imageId' => $this->id('venueFileSpareA'), 'version' => 1]);
        self::assertConflict($this->api, 'stale_object');
        self::assertSame(2, $this->api->json()['currentVersion']);
    }

    public function testMapReferencesMustBelongToTheVenueOfTheMap(): void
    {
        // SEC-07 : image et emplacement sujet d'un autre lieu, à la création comme à la modification.
        $create = '/api/venues/'.$this->id('venueA').'/maps';
        $this->actor()->post($create, ['name' => 'Plan', 'imageId' => $this->id('mapImageB')]);
        self::assertViolation($this->api, 'imageId', 'map.image_not_found');
        $this->api->post($create, ['name' => 'Plan', 'imageId' => $this->id('venueFileSpareA'), 'subjectLocationId' => $this->id('locationFloorB')]);
        self::assertViolation($this->api, 'subjectLocationId', 'map.subject_not_found');

        $update = '/api/maps/'.$this->id('mapA');
        $this->api->put($update, ['name' => 'Plan', 'imageId' => $this->id('venueFileSpareB'), 'version' => 1]);
        self::assertViolation($this->api, 'imageId', 'map.image_not_found');
        $this->api->put($update, ['name' => 'Plan', 'imageId' => $this->id('mapImageA'), 'subjectLocationId' => $this->id('locationRoomB'), 'version' => 1]);
        self::assertViolation($this->api, 'subjectLocationId', 'map.subject_not_found');
        self::assertSame('Plan général A', $this->api->dbString('SELECT name FROM venue_map WHERE id = :id', ['id' => $this->id('mapA')]));

        // Même gérant les deux lieux, un super-administrateur ne mélange pas leurs objets.
        $this->actor(Actor::SA)->post($create, ['name' => 'Plan', 'imageId' => $this->id('mapImageB')]);
        self::assertViolation($this->api, 'imageId', 'map.image_not_found');
    }

    public function testAnUnreadableDryRunFlagNeverRenumbers(): void
    {
        $this->actor()->post('/api/maps/'.$this->id('mapA').'/renumber?dryRun=peut-etre', ['version' => 1]);
        self::assertStatus(400, $this->api);
        self::assertSame(3, $this->api->dbInt('SELECT number FROM map_element WHERE id = :id', ['id' => $this->id('mapElementA')]));
    }

    public function testMoveMap(): void
    {
        $this->actor()->post('/api/maps/'.$this->id('mapPublishedUnusedA').'/move', ['position' => 0, 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame([0, 2], [$this->api->json()['position'], $this->api->json()['version']]);

        $this->api->get('/api/venues/'.$this->id('venueA').'/maps');
        self::assertSame(['Plan de secours', 'Plan général A', 'Plan de la salle Ada (brouillon)'], array_column($this->rows(), 'name'));
        self::assertSame([0, 1, 2], array_column($this->rows(), 'position'));

        $this->api->post('/api/maps/'.$this->id('mapPublishedUnusedA').'/move', ['position' => 2, 'version' => 1]);
        self::assertConflict($this->api, 'stale_object');
    }

    public function testDuplicateMapGivesADraftWithTheSameElements(): void
    {
        $this->actor()->post('/api/maps/'.$this->id('mapA').'/duplicate', ['name' => 'Plan général — variante']);
        self::assertStatus(201, $this->api);
        $copy = $this->api->json();
        self::assertSame(['Plan général — variante', false, 3, 2], [$copy['name'], $copy['published'], $copy['position'], $copy['elementCount']]);
        self::assertNotSame($this->id('mapImageA'), $copy['imageId']);

        $this->api->get('/api/maps/'.self::s($copy['id']).'/elements');
        self::assertSame([3, 7], array_column($this->rows(), 'number'));
        self::assertSame([$this->id('locationRoomA'), $this->id('locationBoothA')], array_column($this->rows(), 'locationId'));
        self::assertCount(1, $this->audit('venue.map.duplicated'));
    }

    public function testPublishAndUnpublish(): void
    {
        $this->actor()->post('/api/maps/'.$this->id('mapDraftA').'/publish', ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame([true, 2], [$this->api->json()['published'], $this->api->json()['version']]);
        $log = $this->audit('venue.map.published');
        self::assertCount(1, $log);
        self::assertSame([$this->id('mapDraftA'), $this->id('venueA')], [$log[0]['object_id'], $log[0]['scope_id']]);

        $this->api->post('/api/maps/'.$this->id('mapDraftA').'/unpublish', ['version' => 1]);
        self::assertConflict($this->api, 'stale_object');
        $this->api->post('/api/maps/'.$this->id('mapDraftA').'/unpublish', ['version' => 2]);
        self::assertSame([false, 3], [$this->api->json()['published'], $this->api->json()['version']]);
    }

    public function testUnpublishAndDeleteAreRefusedWhileAnEventDisplaysTheMap(): void
    {
        $this->actor()->post('/api/maps/'.$this->id('mapA').'/unpublish', ['version' => 1]);
        self::assertConflict($this->api, 'has_dependents');
        self::assertSame(['Festival A'], array_column($this->rows('blockers'), 'label'));

        $this->api->delete('/api/maps/'.$this->id('mapA'));
        self::assertConflict($this->api, 'has_dependents');
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM venue_map WHERE id = :id AND published = true', ['id' => $this->id('mapA')]));
    }

    public function testDeleteMapRemovesElementsImageAndArchivedDisplays(): void
    {
        // Seul un évènement archivé affiche encore le plan : il ne bloque plus.
        $this->api->em()->getConnection()->update('event', ['status' => EventStatus::Archived->value], ['id' => $this->id('eventA')]);
        $this->api->em()->clear();

        $this->actor()->delete('/api/maps/'.$this->id('mapA'));
        self::assertStatus(204, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM map_element WHERE map_id = :id', ['id' => $this->id('mapA')]));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM event_map WHERE map_id = :id', ['id' => $this->id('mapA')]));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM stored_file WHERE id = :id', ['id' => $this->id('mapImageA')]));
        self::assertCount(1, $this->audit('venue.map.deleted'));

        $this->api->get('/api/venues/'.$this->id('venueA').'/maps');
        self::assertSame([0, 1], array_column($this->rows(), 'position'));
    }

    public function testPlaceElementsTakesTheSmallestFreeNumber(): void
    {
        $uri = '/api/maps/'.$this->id('mapA').'/elements';

        $this->actor()->post($uri, ['locationId' => $this->id('locationFreeA'), 'shape' => 'marker', 'points' => [['x' => 0.9, 'y' => 0.1]]]);
        self::assertStatus(201, $this->api);
        $element = $this->api->json();
        self::assertSame([1, 'marker', false, 1], [$element['number'], $element['shape'], $element['labelHidden'], $element['version']]);
        self::assertSame('Rez-de-chaussée › Salle Grace', $element['locationFullName']);
        self::assertSame('room', $element['locationType']);

        $this->api->post($uri, ['locationId' => $this->id('locationUnusedA'), 'shape' => 'polygon', 'points' => self::SQUARE]);
        self::assertSame(2, $this->api->json()['number']);
        self::assertCount(4, $this->rows('points'));
        $this->api->post($uri, ['locationId' => $this->id('locationUnplacedA'), 'shape' => 'marker', 'points' => [['x' => 0.0, 'y' => 1.0]]]);
        self::assertSame(4, $this->api->json()['number']);
    }

    public function testPlaceElementRefusals(): void
    {
        $uri = '/api/maps/'.$this->id('mapA').'/elements';
        $point = [['x' => 0.5, 'y' => 0.5]];

        // PLAN-03 : un emplacement figure au plus une fois sur un plan.
        $this->actor()->post($uri, ['locationId' => $this->id('locationRoomA'), 'shape' => 'marker', 'points' => $point]);
        self::assertConflict($this->api, 'location_already_placed');
        // LIEU-10 : pas d'emplacement désactivé ; SEC-07 : pas d'emplacement d'un autre lieu.
        $this->api->post($uri, ['locationId' => $this->id('locationInactiveA'), 'shape' => 'marker', 'points' => $point]);
        self::assertViolation($this->api, 'locationId', 'map_element.location_inactive');
        $this->api->post($uri, ['locationId' => $this->id('locationRoomB'), 'shape' => 'marker', 'points' => $point]);
        self::assertViolation($this->api, 'locationId', 'map_element.location_not_found');

        // Géométrie.
        $free = $this->id('locationFreeA');
        $this->api->post($uri, ['locationId' => $free, 'shape' => 'marker', 'points' => [['x' => 1.2, 'y' => 0.5]]]);
        self::assertStatus(422, $this->api);
        $this->api->post($uri, ['locationId' => $free, 'shape' => 'marker', 'points' => [['x' => 0.2, 'y' => 0.5], ['x' => 0.3, 'y' => 0.5]]]);
        self::assertViolation($this->api, 'points', 'points.marker_requires_one_point');
        $this->api->post($uri, ['locationId' => $free, 'shape' => 'polygon', 'points' => [['x' => 0.2, 'y' => 0.5], ['x' => 0.3, 'y' => 0.5]]]);
        self::assertViolation($this->api, 'points', 'points.polygon_vertex_count');
        $this->api->post($uri, ['locationId' => $free, 'shape' => 'polygon', 'points' => [['x' => 0.1, 'y' => 0.1], ['x' => 0.5, 'y' => 0.4], ['x' => 0.5, 'y' => 0.1], ['x' => 0.1, 'y' => 0.3]]]);
        self::assertViolation($this->api, 'points', 'points.self_intersecting');

        self::assertSame(2, $this->api->dbInt('SELECT COUNT(*) FROM map_element WHERE map_id = :id', ['id' => $this->id('mapA')]));
    }

    public function testUpdateElement(): void
    {
        $uri = '/api/map-elements/'.$this->id('mapElementA');
        $this->actor()->put($uri, ['points' => [['x' => 0.25, 'y' => 0.75]], 'labelHidden' => true, 'version' => 1]);
        self::assertStatus(200, $this->api);
        $element = $this->api->json();
        self::assertSame([['x' => 0.25, 'y' => 0.75]], array_map(static fn (array $p): array => ['x' => $p['x'], 'y' => $p['y']], self::items($element['points'])));
        self::assertSame([true, 3, 2], [$element['labelHidden'], $element['number'], $element['version']]);

        $this->api->put($uri, ['points' => [['x' => 0.1, 'y' => 0.1]], 'version' => 1]);
        self::assertConflict($this->api, 'stale_object');
        // La forme ne change pas : un marqueur garde un seul point.
        $this->api->put($uri, ['points' => self::SQUARE, 'version' => 2]);
        self::assertViolation($this->api, 'points', 'points.marker_requires_one_point');
    }

    public function testManualNumber(): void
    {
        $uri = '/api/map-elements/'.$this->id('mapElementA').'/number';

        $this->actor()->post($uri, ['number' => 4242, 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame([4242, 2], [$this->api->json()['number'], $this->api->json()['version']]);

        // Numéro pris, sans échange : refus qui nomme l'élément en place.
        $this->api->post($uri, ['number' => 7, 'version' => 2]);
        self::assertConflict($this->api, 'number_taken');
        $problem = $this->api->json();
        self::assertSame([$this->id('mapElementBoothA'), 7, 'Rez-de-chaussée › Salle Ada › Stand 1'], [$problem['elementId'], $problem['number'], $problem['locationFullName']]);

        $this->api->post($uri, ['number' => 7, 'version' => 1]);
        self::assertConflict($this->api, 'stale_object');
        $this->api->post($uri, ['number' => 0, 'version' => 2]);
        self::assertStatus(422, $this->api);
        $this->api->post($uri, ['number' => 10000, 'version' => 2]);
        self::assertStatus(422, $this->api);
    }

    public function testSwapNumbers(): void
    {
        // PLAN-06 : 3 ↔ 7.
        $this->actor()->post('/api/map-elements/'.$this->id('mapElementA').'/number', ['number' => 7, 'swap' => true, 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame(7, $this->api->json()['number']);

        $this->api->get('/api/maps/'.$this->id('mapA').'/elements');
        $numbers = array_column($this->rows(), 'number', 'id');
        self::assertSame(7, $numbers[$this->id('mapElementA')]);
        self::assertSame(3, $numbers[$this->id('mapElementBoothA')]);
        // L'élément échangé a changé : sa version aussi.
        self::assertSame(2, $this->api->dbInt('SELECT version FROM map_element WHERE id = :id', ['id' => $this->id('mapElementBoothA')]));
    }

    public function testRenumberPreviewThenApply(): void
    {
        $uri = '/api/maps/'.$this->id('mapA').'/renumber';

        $this->actor()->post($uri.'?dryRun=true', ['version' => 1]);
        self::assertStatus(200, $this->api);
        $preview = $this->api->json();
        self::assertFalse($preview['applied']);
        $changes = array_map(static fn (array $c): array => [$c['elementId'], $c['oldNumber'], $c['newNumber']], self::items($preview['changes']));
        self::assertSame([[$this->id('mapElementA'), 3, 1], [$this->id('mapElementBoothA'), 7, 2]], $changes);
        self::assertSame('Rez-de-chaussée › Salle Ada', self::items($preview['changes'])[0]['locationFullName']);
        // L'aperçu n'écrit rien.
        self::assertSame(3, $this->api->dbInt('SELECT number FROM map_element WHERE id = :id', ['id' => $this->id('mapElementA')]));

        $this->api->post($uri, ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertTrue($this->api->json()['applied']);
        self::assertCount(2, $this->rows('changes'));
        self::assertSame(1, $this->api->dbInt('SELECT number FROM map_element WHERE id = :id', ['id' => $this->id('mapElementA')]));
        self::assertSame(2, $this->api->dbInt('SELECT number FROM map_element WHERE id = :id', ['id' => $this->id('mapElementBoothA')]));

        // Idempotent : plus rien à changer.
        $version = $this->api->dbInt('SELECT version FROM venue_map WHERE id = :id', ['id' => $this->id('mapA')]);
        $this->api->post($uri, ['version' => $version]);
        self::assertStatus(200, $this->api);
        self::assertSame([], $this->rows('changes'));
    }

    public function testRemoveElementFreesItsNumber(): void
    {
        $this->actor()->delete('/api/map-elements/'.$this->id('mapElementA'));
        self::assertStatus(204, $this->api);

        $this->api->post('/api/maps/'.$this->id('mapA').'/elements', ['locationId' => $this->id('locationRoomA'), 'shape' => 'marker', 'points' => [['x' => 0.5, 'y' => 0.5]]]);
        self::assertStatus(201, $this->api);
        self::assertSame(1, $this->api->json()['number']);
    }

    public function testBoundedReadsShowPublishedMapsOnly(): void
    {
        foreach ([Actor::ORGANIZER, Actor::GE] as $actor) {
            $this->actor($actor)->get('/api/venues/'.$this->id('venueA').'/published-maps');
            self::assertStatus(200, $this->api, $actor);
            self::assertSame(['Plan général A', 'Plan de secours'], array_column($this->rows(), 'name'));
            self::assertArrayNotHasKey('version', $this->rows()[0]);

            $this->api->get('/api/maps/'.$this->id('mapA').'/view');
            self::assertStatus(200, $this->api, $actor);
            $view = $this->api->json();
            self::assertSame([3, 7], array_column(self::items($view['elements']), 'number'));
            self::assertArrayNotHasKey('version', self::items($view['elements'])[0]);

            $this->api->get('/api/maps/'.$this->id('mapA').'/legend');
            self::assertSame([3, 7], array_column($this->rows(), 'number'));
            self::assertSame('Rez-de-chaussée › Salle Ada', $this->rows()[0]['fullName']);

            $this->api->get('/api/maps/'.$this->id('mapDraftA').'/view');
            self::assertStatus(404, $this->api, $actor);
            $this->api->get('/api/maps/'.$this->id('mapA'));
            self::assertStatus(404, $this->api, $actor);
            $this->api->get('/api/maps/'.$this->id('mapA').'/elements');
            self::assertStatus(404, $this->api, $actor);
        }
    }

    public function testPublicMapsOfAPublishedEvent(): void
    {
        $this->api->anonymous()->get('/api/public/events/festival-a/maps');
        self::assertStatus(200, $this->api);
        $maps = $this->rows();
        self::assertSame(['Plan général A'], array_column($maps, 'name'));
        self::assertSame($this->id('mapImageA'), $maps[0]['imageId']);

        $this->api->get('/api/public/events/festival-a/maps/'.$this->id('mapA'));
        self::assertStatus(200, $this->api);
        $map = $this->api->json();
        self::assertSame([3, 7], array_column(self::items($map['elements']), 'number'));
        self::assertSame('Rez-de-chaussée › Salle Ada', self::items($map['elements'])[0]['fullName']);

        // Plan publié mais non affiché par l'évènement, plan d'un autre lieu, évènement inconnu.
        $this->api->get('/api/public/events/festival-a/maps/'.$this->id('mapPublishedUnusedA'));
        self::assertStatus(404, $this->api);
        $this->api->get('/api/public/events/festival-a/maps/'.$this->id('mapB'));
        self::assertStatus(404, $this->api);
        $this->api->get('/api/public/events/inconnu/maps');
        self::assertStatus(404, $this->api);
    }

    public function testNothingIsPublicOnceTheEventOrTheMapIsNoLongerPublished(): void
    {
        $this->api->em()->getConnection()->update('event', ['status' => EventStatus::Draft->value], ['id' => $this->id('eventA')]);
        $this->api->em()->clear();

        // Même pour un gestionnaire : la lecture publique ne dépend pas du demandeur.
        $this->actor()->get('/api/public/events/festival-a/maps');
        self::assertStatus(404, $this->api);
        $this->api->anonymous()->get('/api/public/events/festival-a/maps/'.$this->id('mapA'));
        self::assertStatus(404, $this->api);
    }
}
