<?php

declare(strict_types=1);

namespace App\State\Venue;

use App\ApiResource\Common\Point;
use App\ApiResource\Venue\EquipmentItem;
use App\ApiResource\Venue\LocationNode;
use App\ApiResource\Venue\MapElementForManager;
use App\ApiResource\Venue\MapForManager;
use App\ApiResource\Venue\MapViewElement;
use App\ApiResource\Venue\VenueForManager;
use App\ApiResource\Venue\VenueForOrganizer;
use App\Domain\Venue\Layout\VenueLayout;
use App\Domain\Venue\Map\MapNumbers;
use App\Domain\Venue\Tree\LocationTree;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\LocationEquipment;
use App\Entity\MapElement;
use App\Entity\Venue;
use App\Entity\VenueMap;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Représentations du domaine « lieux » : une classe de sortie par audience (SEC-05), jamais une
 * entité sérialisée telle quelle.
 */
final readonly class VenueViews
{
    public function __construct(private EntityManagerInterface $em, private VenueLayout $layout)
    {
    }

    public function venue(Venue $venue): VenueForManager
    {
        return $this->venues([$venue])[0];
    }

    /**
     * @param list<Venue>             $venues
     * @param array<string, int>|null $activeManagers gestionnaires actifs par lieu, en supervision
     *                                                seulement (INST-06) : l'état d'un compte n'est
     *                                                pas lisible d'un gestionnaire (annexe B)
     *
     * @return list<VenueForManager>
     */
    public function venues(array $venues, ?array $activeManagers = null): array
    {
        $locations = $this->countByVenue(Location::class, $venues);
        $events = $this->countByVenue(Event::class, $venues);

        return array_map(static fn (Venue $v): VenueForManager => new VenueForManager(
            $v->id,
            $v->name,
            $v->address,
            $locations[$v->id->toRfc4122()] ?? 0,
            $events[$v->id->toRfc4122()] ?? 0,
            $v->version,
            $v->city,
            $v->contactDetails,
            $v->accessInfo,
            $v->accessibilityInfo,
            null === $activeManagers ? null : $activeManagers[$v->id->toRfc4122()] ?? 0,
        ), $venues);
    }

    public static function overview(Venue $venue): VenueForOrganizer
    {
        return new VenueForOrganizer($venue->id, $venue->name, $venue->address, $venue->city, $venue->accessInfo, $venue->accessibilityInfo);
    }

    /**
     * @return list<LocationNode> liste à plat, dans l'ordre d'agencement
     */
    public function locations(LocationTree $tree): array
    {
        $equipment = $this->layout->equipmentOf($tree->ordered());

        return array_map(static fn (Location $l): LocationNode => self::node($l, $equipment[$l->id->toRfc4122()] ?? []), $tree->ordered());
    }

    public function location(Location $location): LocationNode
    {
        return self::node($location, $this->layout->equipmentOf([$location])[$location->id->toRfc4122()] ?? []);
    }

    public function map(VenueMap $map): MapForManager
    {
        return $this->maps([$map])[0];
    }

    /**
     * @param list<VenueMap> $maps
     *
     * @return list<MapForManager>
     */
    public function maps(array $maps): array
    {
        $counts = $this->elementCounts($maps);

        return array_map(static fn (VenueMap $m): MapForManager => new MapForManager(
            $m->id,
            $m->venue->id,
            $m->name,
            $m->image->id,
            $m->image->width,
            $m->image->height,
            $m->published,
            $m->position,
            $counts[$m->id->toRfc4122()] ?? 0,
            $m->version,
            $m->subject?->id,
        ), $maps);
    }

    /**
     * @param list<VenueMap> $maps
     *
     * @return array<string, int> nombre d'éléments par identifiant de plan
     */
    public function elementCounts(array $maps): array
    {
        if ([] === $maps) {
            return [];
        }
        /** @var list<array{map: mixed, total: int|string}> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT IDENTITY(e.map) AS map, COUNT(e.id) AS total FROM %s e WHERE e.map IN (:maps) GROUP BY e.map', MapElement::class))
            ->setParameter('maps', $maps)->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[self::key($row['map'])] = (int) $row['total'];
        }

        return $counts;
    }

    public static function element(MapElement $element, LocationTree $tree): MapElementForManager
    {
        $location = $tree->get($element->location->id->toRfc4122()) ?? $element->location;

        return new MapElementForManager(
            $element->id,
            $element->map->id,
            $location->id,
            $tree->fullName($location),
            $location->type,
            $element->shape,
            self::points($element),
            $element->number ?? 0,
            $element->labelHidden,
            $element->version,
        );
    }

    public static function viewElement(MapElement $element, LocationTree $tree): MapViewElement
    {
        $location = $tree->get($element->location->id->toRfc4122()) ?? $element->location;

        return new MapViewElement($element->id, $location->id, $tree->fullName($location), $location->type, $element->shape, self::points($element), $element->number ?? 0, $element->labelHidden);
    }

    /**
     * @return list<Point>
     */
    public static function points(MapElement $element): array
    {
        return array_map(static fn (array $p): Point => new Point($p['x'], $p['y']), MapNumbers::points($element));
    }

    /**
     * @param list<LocationEquipment> $equipment
     */
    private static function node(Location $location, array $equipment): LocationNode
    {
        return new LocationNode(
            $location->id,
            $location->type,
            $location->name,
            $location->position,
            $location->active,
            array_map(static fn (LocationEquipment $e): EquipmentItem => new EquipmentItem($e->name, $e->quantity), $equipment),
            $location->version,
            $location->parent?->id,
            $location->capacity,
            $location->accessibilityNotes,
        );
    }

    /**
     * @param class-string $class  entité portant une relation `venue`
     * @param list<Venue>  $venues
     *
     * @return array<string, int>
     */
    private function countByVenue(string $class, array $venues): array
    {
        if ([] === $venues) {
            return [];
        }
        /** @var list<array{venue: mixed, total: int|string}> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT IDENTITY(x.venue) AS venue, COUNT(x.id) AS total FROM %s x WHERE x.venue IN (:venues) GROUP BY x.venue', $class))
            ->setParameter('venues', $venues)->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[self::key($row['venue'])] = (int) $row['total'];
        }

        return $counts;
    }

    private static function key(mixed $id): string
    {
        return $id instanceof \Symfony\Component\Uid\Uuid ? $id->toRfc4122() : (\is_scalar($id) ? (string) $id : '');
    }
}
