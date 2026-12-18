<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Entity\Enum\LocationType;
use App\Entity\Enum\MapShape;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Location;
use App\Entity\MapElement;
use App\Entity\StoredFile;
use App\Entity\Venue;
use App\Entity\VenueMap;
use App\Tests\Concurrency\Task\MapNumberTask;
use PHPUnit\Framework\Attributes\Group;

/**
 * SEC-14, PLAN-06, PLAN-07 : un numéro n'est jamais porté par deux éléments d'un même plan, même
 * quand placements, numéros manuels, échanges et renumérotations arrivent au même instant.
 */
#[Group('concurrency')]
#[Group('map-numbers')]
final class MapNumbersTest extends ConcurrencyTestCase
{
    private const int ROUNDS = 5;
    private const int ROOMS = 8;

    private string $mapId;

    /** @var list<string> identifiants des salles */
    private array $rooms = [];

    /** @var list<string> identifiants des éléments déjà placés */
    private array $elements = [];

    public function testConcurrentPlacementsGetDistinctNumbers(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->plan(0);

            $results = $this->race(array_map(fn (string $room): array => [MapNumberTask::class, ['action' => 'place', 'map' => $this->mapId, 'location' => $room, 'x' => 0.5, 'y' => 0.5]], $this->rooms));

            self::assertCount(self::ROOMS, self::succeeded($results), json_encode($results, \JSON_THROW_ON_ERROR));
            self::assertSame(range(1, self::ROOMS), $this->numbers(), \sprintf('Tour %d : les plus petits numéros libres, chacun une fois.', $round));
        }
    }

    public function testTwoElementsCannotTakeTheSameManualNumber(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->plan(4);

            $results = $this->race([
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[0], 'number' => 4242, 'swap' => false]],
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[1], 'number' => 4242, 'swap' => false]],
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[2], 'number' => 4242, 'swap' => false]],
            ]);

            self::assertCount(1, self::succeeded($results), \sprintf('Tour %d : un seul élément obtient le numéro. %s', $round, json_encode($results, \JSON_THROW_ON_ERROR)));
            self::assertSame(['number_taken', 'number_taken'], self::refusals($results));
            $this->assertNoDuplicate($round);
            self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM map_element WHERE map_id = :map AND number = 4242', ['map' => $this->mapId]));
        }
    }

    public function testCrossedSwapsKeepTheSameSetOfNumbers(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->plan(4);   // numéros 1 à 4

            $results = $this->race([
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[0], 'number' => 2, 'swap' => true]],
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[1], 'number' => 1, 'swap' => true]],
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[2], 'number' => 1, 'swap' => true]],
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[3], 'number' => 3, 'swap' => true]],
            ]);

            // Une tâche peut être refusée (version périmée par l'échange d'une autre) ; jamais de doublon ni de trou.
            self::assertNotEmpty(self::succeeded($results));
            self::assertSame([], array_diff(self::refusals($results), ['stale_object']), json_encode($results, \JSON_THROW_ON_ERROR));
            self::assertSame([1, 2, 3, 4], $this->numbers(), \sprintf('Tour %d', $round));
        }
    }

    public function testConcurrentRenumberingsAndManualNumbersNeverCollide(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->plan(6, [40, 12, 7, 3, 99, 250]);

            $results = $this->race([
                [MapNumberTask::class, ['action' => 'renumber', 'map' => $this->mapId]],
                [MapNumberTask::class, ['action' => 'renumber', 'map' => $this->mapId]],
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[0], 'number' => 2, 'swap' => false]],
                [MapNumberTask::class, ['action' => 'assign', 'element' => $this->elements[1], 'number' => 5, 'swap' => true]],
                [MapNumberTask::class, ['action' => 'place', 'map' => $this->mapId, 'location' => $this->rooms[6], 'x' => 0.9, 'y' => 0.9]],
                [MapNumberTask::class, ['action' => 'place', 'map' => $this->mapId, 'location' => $this->rooms[7], 'x' => 0.1, 'y' => 0.9]],
            ]);

            $context = \sprintf('Tour %d : %s', $round, json_encode($results, \JSON_THROW_ON_ERROR));
            // Les deux renumérotations et les deux placements aboutissent toujours ; un numéro manuel peut être refusé.
            self::assertGreaterThanOrEqual(4, \count(self::succeeded($results)), $context);
            self::assertSame([], array_diff(self::refusals($results), ['number_taken', 'stale_object']), $context);
            $this->assertNoDuplicate($round);
            self::assertCount(8, $this->numbers(), $context);

            // Une renumérotation de plus, seule, remet 1..N.
            $this->race([[MapNumberTask::class, ['action' => 'renumber', 'map' => $this->mapId]]]);
            self::assertSame(range(1, 8), $this->numbers(), $context);
        }
    }

    /**
     * LIEU-06 : supprimer un emplacement pendant qu'on le place. L'un des deux l'emporte, l'autre est
     * refusé proprement ; jamais d'élément orphelin, jamais d'erreur interne.
     */
    public function testDeletingALocationWhileItIsPlaced(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->plan(0);

            $results = $this->race([
                [MapNumberTask::class, ['action' => 'delete-location', 'location' => $this->rooms[0]]],
                [MapNumberTask::class, ['action' => 'place', 'map' => $this->mapId, 'location' => $this->rooms[0], 'x' => 0.5, 'y' => 0.5]],
            ]);

            $context = \sprintf('Tour %d : %s', $round, json_encode($results, \JSON_THROW_ON_ERROR));
            self::assertCount(1, self::succeeded($results), $context);
            self::assertContains(self::refusals($results), [['has_dependents'], ['validation_failed']], $context);
            $locations = $this->scalar('SELECT COUNT(*) FROM location WHERE id = :id', ['id' => $this->rooms[0]]);
            self::assertSame($locations, $this->scalar('SELECT COUNT(*) FROM map_element WHERE map_id = :map', ['map' => $this->mapId]), $context);
        }
    }

    /**
     * Un lieu, un étage, huit salles, un plan ; les `$placed` premières salles sont déjà sur le plan.
     *
     * @param list<int>|null $numbers numéros des éléments déjà placés (par défaut 1, 2, 3…)
     */
    private function plan(int $placed, ?array $numbers = null): void
    {
        foreach (['map_element', 'event_map', 'venue_map', 'location_equipment', 'location', 'stored_file', 'venue_manager', 'venue'] as $table) {
            $this->connection()->executeStatement('DELETE FROM '.$table);
        }
        $em = $this->em();
        $em->clear();
        $now = new \DateTimeImmutable('2027-03-20 10:00:00', new \DateTimeZone('UTC'));

        $venue = new Venue('Halle', '1 rue du Test', $now);
        $em->persist($venue);
        $floor = new Location($venue, LocationType::Floor, 'Rez-de-chaussée');
        $em->persist($floor);
        $image = new StoredFile(bin2hex(random_bytes(20)), StoredFilePurpose::MapBackground, 'image/png', 16, 16, 100, $now);
        $image->venue = $venue;
        $em->persist($image);
        $map = new VenueMap($venue, 'Plan', $image);
        $em->persist($map);

        $this->rooms = [];
        $this->elements = [];
        for ($i = 0; $i < self::ROOMS; ++$i) {
            $room = new Location($venue, LocationType::Room, 'Salle '.($i + 1));
            $room->parent = $floor;
            $room->position = $i;
            $em->persist($room);
            $this->rooms[] = $room->id->toRfc4122();
            if ($i < $placed) {
                $element = new MapElement($map, $room, MapShape::Marker, [['x' => 0.1 + 0.1 * $i, 'y' => 0.5]]);
                $element->number = $numbers[$i] ?? $i + 1;
                $em->persist($element);
                $this->elements[] = $element->id->toRfc4122();
            }
        }
        $em->flush();
        $em->clear();
        $this->mapId = $map->id->toRfc4122();
    }

    /**
     * @return list<int> numéros du plan, triés
     */
    private function numbers(): array
    {
        /** @var list<int|string|null> $numbers */
        $numbers = $this->connection()->fetchFirstColumn('SELECT number FROM map_element WHERE map_id = :map ORDER BY number', ['map' => $this->mapId]);

        return array_map(static function (int|string|null $number): int {
            self::assertNotNull($number, 'Aucun élément ne reste sans numéro.');

            return (int) $number;
        }, $numbers);
    }

    private function assertNoDuplicate(int $round): void
    {
        $numbers = $this->numbers();
        self::assertCount(\count($numbers), array_unique($numbers), \sprintf('Tour %d : doublon dans %s', $round, json_encode($numbers, \JSON_THROW_ON_ERROR)));
    }
}
