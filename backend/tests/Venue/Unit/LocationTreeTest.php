<?php

declare(strict_types=1);

namespace App\Tests\Venue\Unit;

use App\Domain\Venue\Tree\LocationRules;
use App\Domain\Venue\Tree\LocationTree;
use App\Entity\Enum\LocationType;
use App\Entity\Location;
use App\Entity\Venue;
use PHPUnit\Framework\TestCase;

/**
 * LIEU-04 : arbre étage → salle → stand, ordre d'agencement, nom complet.
 */
final class LocationTreeTest extends TestCase
{
    private Venue $venue;

    protected function setUp(): void
    {
        $this->venue = new Venue('Halle', '1 rue du Test', new \DateTimeImmutable('2027-01-01'));
    }

    public function testOrderIsDepthFirstBySiblingPosition(): void
    {
        $ground = $this->location(LocationType::Floor, 'RDC', null, 0);
        $first = $this->location(LocationType::Floor, 'Étage 1', null, 1);
        $ada = $this->location(LocationType::Room, 'Ada', $ground, 1);
        $grace = $this->location(LocationType::Room, 'Grace', $ground, 0);
        $booth = $this->location(LocationType::Booth, 'Stand 1', $ada, 0);
        $hedy = $this->location(LocationType::Room, 'Hedy', $first, 0);

        // Ordre d'entrée quelconque.
        $tree = new LocationTree([$hedy, $booth, $first, $ada, $ground, $grace]);

        self::assertSame(['RDC', 'Grace', 'Ada', 'Stand 1', 'Étage 1', 'Hedy'], array_map(static fn (Location $l): string => $l->name, $tree->ordered()));
        self::assertSame(3, $tree->rank($booth));
        self::assertSame([$grace, $ada], $tree->childrenOf($ground));
        self::assertSame([$ground, $first], $tree->childrenOf(null));
        self::assertSame([$ada, $ground], $tree->ancestorsOf($booth));
        self::assertSame([$ada, $booth], $tree->subtreeOf($ada));
        self::assertSame($ground, $tree->floorOf($booth));
        self::assertSame($first, $tree->floorOf($first));
        self::assertSame('RDC'.LocationRules::SEPARATOR.'Ada'.LocationRules::SEPARATOR.'Stand 1', $tree->fullName($booth));
        self::assertSame('RDC', $tree->fullName($ground));
        self::assertSame($ada, $tree->get($ada->id->toRfc4122()));
        self::assertNull($tree->get('00000000-0000-7000-8000-000000000000'));
    }

    public function testParentTypeRules(): void
    {
        self::assertNull(LocationRules::parentType(LocationType::Floor));
        self::assertSame(LocationType::Floor, LocationRules::parentType(LocationType::Room));
        self::assertSame(LocationType::Room, LocationRules::parentType(LocationType::Booth));
        self::assertSame([0, 1, 2], [LocationRules::depth(LocationType::Floor), LocationRules::depth(LocationType::Room), LocationRules::depth(LocationType::Booth)]);
    }

    private function location(LocationType $type, string $name, ?Location $parent, int $position): Location
    {
        $location = new Location($this->venue, $type, $name);
        $location->parent = $parent;
        $location->position = $position;

        return $location;
    }
}
