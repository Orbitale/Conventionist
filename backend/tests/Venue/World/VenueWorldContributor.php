<?php

declare(strict_types=1);

namespace App\Tests\Venue\World;

use App\Domain\File\FileStorage;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\LocationType;
use App\Entity\Enum\MapShape;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Event;
use App\Entity\EventMap;
use App\Entity\Location;
use App\Entity\LocationEquipment;
use App\Entity\MapElement;
use App\Entity\StoredFile;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Entity\VenueMap;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\Services;
use App\Tests\Security\Tooling\UploadFixtures;
use App\Tests\Security\World\MatrixWorld;
use App\Tests\Security\World\WorldContributor;

/**
 * Monde de référence des lieux (C2), symétrique pour les associations A et B : agencement, plans,
 * fichiers. Noms et rôles : `tests/Security/matrix-drafts/WORLD-NEEDS.md`, section « Lieu A (C2) »
 * (mêmes noms avec le suffixe `B` pour le lieu B, géré par GL_OTHER).
 *
 * Tout objet modifiable est à la version 1 : les compléments apportés aux objets du socle et les
 * états sont écrits par SQL direct, sans passer par l'unité de travail (qui incrémenterait la version).
 *
 * | Nom (A / B)                | Objet |
 * |---|---|
 * | `venueSpare`               | second lieu des mêmes gestionnaires, sans évènement ni emplacement |
 * | `venueManagerSpare`        | gestionnaire supplémentaire (compte hors acteurs), ajouté en dernier |
 * | `venueOrganizer`           | ligne d'organisateur autorisé (ORGANIZER pour A, compte dédié pour B) |
 * | `locationFloor`            | étage |
 * | `locationRoom`             | salle de l'étage : capacité, notes, matériel |
 * | `locationBooth`            | stand de la salle, avec un frère (`locationInactive`) |
 * | `locationInactive`         | stand désactivé de la salle |
 * | `locationFree`, `locationUnused`, `locationUnplaced` | salles de l'étage, sur aucun plan |
 * | `mapImage`, `venueFileSpare` | fichiers du lieu : fond de `map` ; image encore utilisée par aucun plan |
 * | `map`                      | plan publié (sujet : l'étage), 2 éléments numérotés 3 et 7, affiché par `eventA` / `eventB` |
 * | `mapElement`               | marqueur de la salle sur `map`, numéro 3 |
 * | `mapElementBooth`          | polygone du stand sur `map`, numéro 7 |
 * | `mapDraft`                 | plan brouillon, avec sujet |
 * | `mapPublishedUnused`       | plan publié qu'aucun évènement n'affiche |
 * | `eventMap`                 | ligne « l'évènement affiche le plan » |
 */
final class VenueWorldContributor implements WorldContributor
{
    public function order(): int
    {
        return 10;
    }

    public function build(MatrixWorld $world): void
    {
        $organizerB = $world->api->createUser('venue-organizer-b@matrix.test', displayName: 'Organisatrice du lieu B');
        $spareA = $world->api->createUser('venue-manager-spare-a@matrix.test', displayName: 'Gestionnaire en plus A');
        $spareB = $world->api->createUser('venue-manager-spare-b@matrix.test', displayName: 'Gestionnaire en plus B');

        $this->buildVenue($world, 'A', [Actor::GL, Actor::AD_GL], $world->user(Actor::ORGANIZER), $spareA, 'eventA');
        $this->buildVenue($world, 'B', [Actor::GL_OTHER], $organizerB, $spareB, 'eventB');
        $world->em()->flush();
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        if (!\in_array($resource, ['file', 'map'], true)) {
            return false;
        }
        $connection = $world->em()->getConnection();
        $world->em()->flush();
        $eventId = $world->scalar('eventA');
        $mapId = $world->scalar('mapA');

        $handled = match ($state) {
            // L'évènement A repasse en brouillon : plus aucun évènement publié n'affiche le plan A.
            'event_draft' => $connection->update('event', ['status' => EventStatus::Draft->value], ['id' => $eventId]),
            'event_archived' => $connection->update('event', ['status' => EventStatus::Archived->value], ['id' => $eventId]),
            // Le plan A repasse en brouillon et sort des plans affichés.
            'map_draft' => (int) $connection->delete('event_map', ['map_id' => $mapId]) + (int) $connection->executeStatement('UPDATE venue_map SET published = false WHERE id = :id', ['id' => $mapId]),
            default => null,
        };
        if (null === $handled) {
            return false;
        }
        $world->em()->clear();

        return true;
    }

    /**
     * @param list<string> $managers acteurs gestionnaires du lieu (déjà rattachés par le socle)
     */
    private function buildVenue(MatrixWorld $world, string $suffix, array $managers, User $organizer, User $spareManager, string $eventName): void
    {
        $em = $world->em();
        $now = $world->now();
        $venue = $world->get('venue'.$suffix);
        \assert($venue instanceof Venue);
        $event = $world->get($eventName);
        \assert($event instanceof Event);

        // Champs facultatifs du lieu du socle, sans changer sa version.
        $em->getConnection()->update('venue', [
            'city' => 'Ville '.$suffix,
            'contact_details' => 'Accueil : 01 23 45 67 89',
            'access_info' => 'Tram B, arrêt Paix',
            'accessibility_info' => 'Rampe côté cour, ascenseur',
        ], ['id' => $venue->id->toRfc4122()]);
        $em->refresh($venue);

        $spare = new Venue('Annexe '.$suffix, '9 rue des Lilas, Ville '.$suffix, $now);
        $spare->city = 'Ville '.$suffix;
        $spare->contactDetails = 'Sur rendez-vous';
        $spare->accessInfo = 'Bus 12';
        $spare->accessibilityInfo = 'De plain-pied';
        $em->persist($spare);
        $world->set('venueSpare'.$suffix, $spare);
        foreach ($managers as $actor) {
            $em->persist(new VenueManager($spare, $world->user($actor), $now));
        }

        // Aucun acteur n'est le dernier gestionnaire d'un lieu : la suppression de compte reste possible.
        $em->persist(new VenueManager($spare, $spareManager, $now));

        $spareRow = new VenueManager($venue, $spareManager, $now);
        $em->persist($spareRow);
        $world->set('venueManagerSpare'.$suffix, $spareRow);

        $organizerRow = $em->getRepository(VenueAuthorizedOrganizer::class)->findOneBy(['venue' => $venue, 'user' => $organizer]);
        if (null === $organizerRow) {
            $organizerRow = new VenueAuthorizedOrganizer($venue, $organizer, $now);
            $em->persist($organizerRow);
        }
        $world->set('venueOrganizer'.$suffix, $organizerRow);
        $em->persist(new VenueAuthorizedOrganizer($spare, $organizer, $now));

        // Agencement : un étage, quatre salles, deux stands dans la première.
        $floor = $this->location($world, 'locationFloor'.$suffix, $venue, LocationType::Floor, 'Rez-de-chaussée', null, 0);
        $room = $this->location($world, 'locationRoom'.$suffix, $venue, LocationType::Room, 'Salle Ada', $floor, 0, settings: true);
        $booth = $this->location($world, 'locationBooth'.$suffix, $venue, LocationType::Booth, 'Stand 1', $room, 0, settings: true);
        $this->location($world, 'locationInactive'.$suffix, $venue, LocationType::Booth, 'Stand 2 (fermé)', $room, 1, settings: true, active: false);
        $this->location($world, 'locationFree'.$suffix, $venue, LocationType::Room, 'Salle Grace', $floor, 1, settings: true);
        $this->location($world, 'locationUnused'.$suffix, $venue, LocationType::Room, 'Réserve', $floor, 2, settings: true);
        $this->location($world, 'locationUnplaced'.$suffix, $venue, LocationType::Room, 'Salle Hedy', $floor, 3, settings: true);

        // Fichiers : contenu réel sur le disque, sous un nom déterministe (aucune accumulation d'un test à l'autre).
        $image = $this->file($world, 'mapImage'.$suffix, $venue);
        $this->file($world, 'venueFileSpare'.$suffix, $venue);
        $draftImage = $this->file($world, 'mapDraftImage'.$suffix, $venue);
        $unusedImage = $this->file($world, 'mapPublishedUnusedImage'.$suffix, $venue);

        $map = $this->map($world, 'map'.$suffix, $venue, 'Plan général '.$suffix, $image, $floor, 0, true);
        $this->map($world, 'mapDraft'.$suffix, $venue, 'Plan de la salle Ada (brouillon)', $draftImage, $room, 1, false);
        $this->map($world, 'mapPublishedUnused'.$suffix, $venue, 'Plan de secours', $unusedImage, $floor, 2, true);

        $marker = new MapElement($map, $room, MapShape::Marker, [['x' => 0.5, 'y' => 0.25]]);
        $marker->number = 3;
        $polygon = new MapElement($map, $booth, MapShape::Polygon, [['x' => 0.1, 'y' => 0.6], ['x' => 0.3, 'y' => 0.6], ['x' => 0.3, 'y' => 0.8], ['x' => 0.1, 'y' => 0.8]]);
        $polygon->number = 7;
        $em->persist($marker);
        $em->persist($polygon);
        $world->set('mapElement'.$suffix, $marker);
        $world->set('mapElementBooth'.$suffix, $polygon);

        // Le plan n'est affiché que par l'évènement publié de l'association.
        $displayed = new EventMap($event, $map);
        $em->persist($displayed);
        $world->set('eventMap'.$suffix, $displayed);
    }

    private function location(MatrixWorld $world, string $name, Venue $venue, LocationType $type, string $label, ?Location $parent, int $position, bool $settings = false, bool $active = true): Location
    {
        $location = new Location($venue, $type, $label);
        $location->parent = $parent;
        $location->position = $position;
        $location->active = $active;
        $world->em()->persist($location);
        if ($settings) {
            $location->capacity = 30;
            $location->accessibilityNotes = 'Accès de plain-pied';
            $equipment = new LocationEquipment($location, 'Tables');
            $equipment->quantity = 4;
            $world->em()->persist($equipment);
        }
        $world->set($name, $location);

        return $location;
    }

    private function map(MatrixWorld $world, string $name, Venue $venue, string $label, StoredFile $image, Location $subject, int $position, bool $published): VenueMap
    {
        $map = new VenueMap($venue, $label, $image);
        $map->subject = $subject;
        $map->position = $position;
        $map->published = $published;
        $world->em()->persist($map);
        $world->set($name, $map);

        return $map;
    }

    private function file(MatrixWorld $world, string $name, Venue $venue): StoredFile
    {
        $storage = Services::get($world->container, FileStorage::class);
        $storageName = sha1('matrix-world-'.$name);
        $bytes = self::png();
        $path = $storage->path($storageName);
        if (!is_file($path)) {
            @mkdir(\dirname($path), 0o750, true);
            file_put_contents($path, $bytes);
        }

        $file = new StoredFile($storageName, StoredFilePurpose::MapBackground, 'image/png', 16, 16, \strlen($bytes), $world->now());
        $file->venue = $venue;
        $world->em()->persist($file);
        $world->set($name, $file);

        return $file;
    }

    /**
     * Image PNG valide de 16 × 16 px.
     */
    public static function png(): string
    {
        return UploadFixtures::image('png', '16x16');
    }
}
