<?php

declare(strict_types=1);

namespace App\Tests\Venue\Unit;

use App\Domain\Venue\Geometry\ShapeRules;
use App\Entity\Enum\MapShape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-03 : validation géométrique d'un élément de plan (coordonnées relatives de 0 à 1).
 */
final class ShapeRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{MapShape, list<array{float, float}>, string|null}>
     */
    public static function shapes(): iterable
    {
        $square = [[0.1, 0.1], [0.4, 0.1], [0.4, 0.4], [0.1, 0.4]];

        yield 'marqueur valide' => [MapShape::Marker, [[0.5, 0.5]], null];
        yield 'marqueur sur le bord' => [MapShape::Marker, [[0.0, 1.0]], null];
        yield 'marqueur sans point' => [MapShape::Marker, [], ShapeRules::MARKER_POINT_COUNT];
        yield 'marqueur à deux points' => [MapShape::Marker, [[0.1, 0.1], [0.2, 0.2]], ShapeRules::MARKER_POINT_COUNT];
        yield 'marqueur hors image' => [MapShape::Marker, [[1.01, 0.5]], ShapeRules::OUT_OF_BOUNDS];
        yield 'marqueur négatif' => [MapShape::Marker, [[0.5, -0.001]], ShapeRules::OUT_OF_BOUNDS];
        yield 'marqueur non fini' => [MapShape::Marker, [[\NAN, 0.5]], ShapeRules::OUT_OF_BOUNDS];

        yield 'carré' => [MapShape::Polygon, $square, null];
        yield 'triangle' => [MapShape::Polygon, [[0.1, 0.1], [0.4, 0.1], [0.25, 0.4]], null];
        yield 'polygone concave' => [MapShape::Polygon, [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.3, 0.2], [0.1, 0.5]], null];
        yield 'deux sommets' => [MapShape::Polygon, [[0.1, 0.1], [0.4, 0.1]], ShapeRules::POLYGON_VERTEX_COUNT];
        yield 'trop de sommets' => [MapShape::Polygon, self::circle(ShapeRules::MAX_VERTICES + 1), ShapeRules::POLYGON_VERTEX_COUNT];
        yield 'nombre maximal de sommets' => [MapShape::Polygon, self::circle(ShapeRules::MAX_VERTICES), null];
        yield 'sommet hors image' => [MapShape::Polygon, [[0.1, 0.1], [1.4, 0.1], [0.4, 0.4]], ShapeRules::OUT_OF_BOUNDS];
        yield 'sommets consécutifs confondus' => [MapShape::Polygon, [[0.1, 0.1], [0.1, 0.1], [0.4, 0.4], [0.1, 0.4]], ShapeRules::DUPLICATE_VERTEX];
        yield 'premier et dernier confondus' => [MapShape::Polygon, [[0.1, 0.1], [0.4, 0.1], [0.4, 0.4], [0.1, 0.1]], ShapeRules::DUPLICATE_VERTEX];
        yield 'sommets alignés' => [MapShape::Polygon, [[0.1, 0.1], [0.2, 0.2], [0.3, 0.3]], ShapeRules::DEGENERATE];
        yield 'nœud papillon' => [MapShape::Polygon, [[0.1, 0.1], [0.5, 0.4], [0.5, 0.1], [0.1, 0.3]], ShapeRules::SELF_INTERSECTING];
        yield 'nœud papillon symétrique (aire nulle)' => [MapShape::Polygon, [[0.1, 0.1], [0.4, 0.4], [0.4, 0.1], [0.1, 0.4]], ShapeRules::DEGENERATE];
    }

    /**
     * @param list<array{float, float}> $points
     */
    #[DataProvider('shapes')]
    public function testViolation(MapShape $shape, array $points, ?string $expected): void
    {
        $points = array_map(static fn (array $p): array => ['x' => $p[0], 'y' => $p[1]], $points);

        self::assertSame($expected, ShapeRules::violation($shape, $points));
    }

    public function testAnchorIsThePointOfAMarkerAndTheBoundingBoxCentreOfAPolygon(): void
    {
        self::assertSame(['x' => 0.3, 'y' => 0.7], ShapeRules::anchor([['x' => 0.3, 'y' => 0.7]]));

        $anchor = ShapeRules::anchor([['x' => 0.1, 'y' => 0.6], ['x' => 0.3, 'y' => 0.6], ['x' => 0.3, 'y' => 0.8], ['x' => 0.1, 'y' => 0.8]]);
        self::assertEqualsWithDelta(0.2, $anchor['x'], 1e-9);
        self::assertEqualsWithDelta(0.7, $anchor['y'], 1e-9);
    }

    /**
     * @return list<array{float, float}>
     */
    private static function circle(int $vertices): array
    {
        $points = [];
        for ($i = 0; $i < $vertices; ++$i) {
            $angle = 2 * \M_PI * $i / $vertices;
            $points[] = [0.5 + 0.4 * cos($angle), 0.5 + 0.4 * sin($angle)];
        }

        return $points;
    }
}
