<?php

declare(strict_types=1);

namespace App\Domain\Venue\Map;

use App\Domain\Venue\Geometry\ShapeRules;
use App\Domain\Venue\Layout\VenueLayout;
use App\Domain\Venue\Numbering\MapNumbering;
use App\Domain\Venue\Numbering\PlacedElement;
use App\Domain\Venue\Tree\LocationTree;
use App\Entity\Enum\MapShape;
use App\Entity\Location;
use App\Entity\MapElement;
use App\Entity\VenueMap;
use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\State\Common\Versions;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Numéros des éléments d'un plan (PLAN-06 à PLAN-08, SEC-14). Un doublon est impossible :
 *
 *  - toute écriture de numéro (placement d'un élément, numéro manuel, échange, renumérotation) se
 *    fait dans une transaction qui prend d'abord le **verrou de ligne du plan** (`SELECT … FOR
 *    UPDATE`) : deux écritures sur le même plan ne se croisent jamais, et chacune relit l'état
 *    réel après avoir obtenu le verrou ;
 *  - la base porte en plus l'unicité `(plan, numéro)` : un échange ou une renumérotation passe par
 *    `number = NULL` (deux temps) pour ne jamais la violer en cours de route ; si elle l'était
 *    malgré tout, l'opération répond 409 `number_taken` au lieu d'une erreur interne.
 */
final readonly class MapNumbers
{
    public const int MAX_ELEMENTS = 500;

    public function __construct(private EntityManagerInterface $em, private VenueLayout $layout)
    {
    }

    /**
     * Place un emplacement sur le plan avec le plus petit numéro libre (PLAN-03, PLAN-06).
     *
     * @param list<array{x: float, y: float}> $points
     */
    public function place(VenueMap $map, Location $location, MapShape $shape, array $points): MapElement
    {
        return $this->locked($map, function () use ($map, $location, $shape, $points): MapElement {
            $connection = $this->em->getConnection();
            // Attend une suppression en cours de l'emplacement, puis constate son état réel (LIEU-06, LIEU-10).
            $active = $connection->fetchOne('SELECT CASE WHEN active THEN 1 ELSE 0 END FROM location WHERE id = :id FOR SHARE', ['id' => $location->id->toRfc4122()]);
            if (1 !== $active) {
                Violations::fail(['locationId' => false === $active ? 'map_element.location_not_found' : 'map_element.location_inactive']);
            }
            /** @var list<array{location_id: string, number: int|string|null, id: string}> $rows */
            $rows = $connection->fetchAllAssociative('SELECT id, location_id, number FROM map_element WHERE map_id = :map', ['map' => $map->id->toRfc4122()]);
            foreach ($rows as $row) {
                if ($row['location_id'] === $location->id->toRfc4122()) {
                    throw ApiProblemException::conflict('location_already_placed', 'Cet emplacement est déjà sur le plan.', ['elementId' => $row['id']]);
                }
            }
            if (\count($rows) >= self::MAX_ELEMENTS) {
                throw ApiProblemException::conflict('element_limit', 'Un plan porte au plus 500 éléments.', ['limit' => self::MAX_ELEMENTS]);
            }

            $element = new MapElement($map, $location, $shape, $points);
            $element->number = MapNumbering::smallestFree(array_map(static fn (array $row): ?int => null === $row['number'] ? null : (int) $row['number'], $rows));
            $this->em->persist($element);

            return $element;
        });
    }

    /**
     * Numéro manuel (PLAN-08). Si le numéro est pris : refus `number_taken` qui désigne l'élément
     * qui le porte, ou échange des deux numéros si `$swap`.
     */
    public function assign(MapElement $element, int $number, bool $swap, int $expectedVersion): MapElement
    {
        if ($number < MapNumbering::MIN || $number > MapNumbering::MAX) {
            throw new \InvalidArgumentException('Numéro hors de 1–9999.');
        }
        $map = $element->map;

        $this->locked($map, function () use ($element, $map, $number, $swap, $expectedVersion): void {
            $connection = $this->em->getConnection();
            $id = $element->id->toRfc4122();
            // État réel, relu sous verrou : l'entité a pu être chargée avant une écriture concurrente.
            $current = $connection->fetchAssociative('SELECT number, version FROM map_element WHERE id = :id', ['id' => $id]);
            if (false === $current) {
                throw Versions::stale($expectedVersion + 1);
            }
            if (self::int($current['version']) !== $expectedVersion) {
                throw Versions::stale(self::int($current['version']));
            }
            $old = null === $current['number'] ? null : self::int($current['number']);
            if ($old === $number) {
                return;
            }

            $holder = $connection->fetchAssociative('SELECT id, location_id FROM map_element WHERE map_id = :map AND number = :number AND id <> :id', ['map' => $map->id->toRfc4122(), 'number' => $number, 'id' => $id]);
            if (false !== $holder) {
                if (!$swap) {
                    $location = $this->em->find(Location::class, \Symfony\Component\Uid\Uuid::fromString(\is_string($holder['location_id']) ? $holder['location_id'] : ''));
                    throw ApiProblemException::conflict('number_taken', 'Ce numéro est déjà porté par un autre élément.', ['elementId' => $holder['id'], 'number' => $number, 'locationFullName' => null === $location ? '' : $this->layout->tree($map->venue)->fullName($location)]);
                }
                // Échange en deux temps : l'unicité (plan, numéro) n'est jamais violée.
                $connection->executeStatement('UPDATE map_element SET number = NULL WHERE id = :id', ['id' => $id]);
                $connection->executeStatement('UPDATE map_element SET number = :number, version = version + 1 WHERE id = :id', ['number' => $old, 'id' => $holder['id']]);
            }
            $connection->executeStatement('UPDATE map_element SET number = :number, version = version + 1 WHERE id = :id', ['number' => $number, 'id' => $id]);
        });

        $this->em->refresh($element);

        return $element;
    }

    /**
     * Renumérotation de 1 à N (PLAN-07). `$dryRun` : calcule l'aperçu sans rien écrire.
     *
     * @return list<array{element: MapElement, fullName: string, old: int, new: int}> éléments dont le numéro change, par nouveau numéro
     */
    public function renumber(VenueMap $map, bool $dryRun, ?int $expectedVersion = null): array
    {
        if ($dryRun) {
            if (null !== $expectedVersion) {
                Versions::check($map, $expectedVersion);
            }

            return $this->changes($map);
        }

        return $this->locked($map, function () use ($map, $expectedVersion): array {
            $connection = $this->em->getConnection();
            if (null !== $expectedVersion) {
                $version = self::int($connection->fetchOne('SELECT version FROM venue_map WHERE id = :id', ['id' => $map->id->toRfc4122()]));
                if ($version !== $expectedVersion) {
                    throw Versions::stale($version);
                }
            }

            $changes = $this->changes($map);
            if ([] === $changes) {
                return [];
            }
            $ids = array_map(static fn (array $change): string => $change['element']->id->toRfc4122(), $changes);
            $connection->executeStatement('UPDATE map_element SET number = NULL WHERE id IN (:ids)', ['ids' => $ids], ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING]);
            foreach ($changes as $change) {
                $connection->executeStatement('UPDATE map_element SET number = :number, version = version + 1 WHERE id = :id', ['number' => $change['new'], 'id' => $change['element']->id->toRfc4122()]);
            }

            return $changes;
        });
    }

    /**
     * Éléments d'un plan, triés par numéro.
     *
     * @return list<MapElement>
     */
    public function elements(VenueMap $map, bool $fresh = false): array
    {
        $query = $this->em->createQueryBuilder()->select('e', 'l')->from(MapElement::class, 'e')->join('e.location', 'l')
            ->where('e.map = :map')->setParameter('map', $map)
            ->orderBy('e.number', 'ASC')->addOrderBy('e.id', 'ASC')->getQuery();
        if ($fresh) {
            $query->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true);
        }
        /** @var list<MapElement> $elements */
        $elements = $query->getResult();

        return $elements;
    }

    /**
     * Vue de la numérotation pour l'algorithme pur.
     *
     * @param list<MapElement> $elements
     *
     * @return list<PlacedElement>
     */
    public static function placed(array $elements, LocationTree $tree): array
    {
        $placed = [];
        foreach ($elements as $element) {
            $location = $tree->get($element->location->id->toRfc4122()) ?? $element->location;
            $anchor = ShapeRules::anchor(self::points($element));
            $placed[] = new PlacedElement(
                $element->id->toRfc4122(),
                $location->id->toRfc4122(),
                array_map(static fn (Location $l): string => $l->id->toRfc4122(), $tree->ancestorsOf($location)),
                $tree->rank($tree->floorOf($location)),
                $tree->rank($location),
                $anchor['x'],
                $anchor['y'],
            );
        }

        return $placed;
    }

    /**
     * Points d'un élément, toujours en flottants (le JSON stocké rend `1` pour `1.0`).
     *
     * @return list<array{x: float, y: float}>
     */
    public static function points(MapElement $element): array
    {
        $points = [];
        foreach ($element->points as $point) {
            $points[] = ['x' => (float) $point['x'], 'y' => (float) $point['y']];
        }

        return $points;
    }

    /**
     * @return list<array{element: MapElement, fullName: string, old: int, new: int}>
     */
    private function changes(VenueMap $map): array
    {
        $elements = $this->elements($map, true);
        $tree = $this->layout->tree($map->venue);
        $numbers = MapNumbering::renumber(self::placed($elements, $tree));

        $changes = [];
        foreach ($elements as $element) {
            $new = $numbers[$element->id->toRfc4122()];
            if ($element->number !== $new) {
                $location = $tree->get($element->location->id->toRfc4122()) ?? $element->location;
                $changes[] = ['element' => $element, 'fullName' => $tree->fullName($location), 'old' => $element->number ?? 0, 'new' => $new];
            }
        }
        usort($changes, static fn (array $a, array $b): int => $a['new'] <=> $b['new']);

        return $changes;
    }

    /**
     * Exécute `$work` dans une transaction qui détient le verrou de ligne du plan.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function locked(VenueMap $map, callable $work): mixed
    {
        try {
            return Transaction::run($this->em, function () use ($map, $work): mixed {
                $locked = $this->em->getConnection()->fetchOne('SELECT id FROM venue_map WHERE id = :id FOR UPDATE', ['id' => $map->id->toRfc4122()]);
                if (false === $locked) {
                    throw ApiProblemException::conflict('stale_object', 'Le plan a été supprimé.');
                }

                return $work();
            });
        } catch (UniqueConstraintViolationException) {
            // Filet de sécurité : la contrainte de la base a refusé un doublon que le verrou aurait dû empêcher.
            throw ApiProblemException::conflict('number_taken', 'Ce numéro est déjà porté par un autre élément.');
        }
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
