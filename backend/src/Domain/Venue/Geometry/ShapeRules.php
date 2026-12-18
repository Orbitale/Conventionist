<?php

declare(strict_types=1);

namespace App\Domain\Venue\Geometry;

use App\Entity\Enum\MapShape;

/**
 * Validation géométrique d'un élément de plan (PLAN-03, SECURITY annexe A). Règle pure.
 *
 * Coordonnées relatives à l'image, de 0 à 1. Un marqueur a exactement un point ; un polygone a de
 * 3 à 50 sommets distincts, une aire non nulle et des côtés qui ne se croisent pas.
 */
final class ShapeRules
{
    public const int MIN_VERTICES = 3;
    public const int MAX_VERTICES = 50;

    public const string MARKER_POINT_COUNT = 'points.marker_requires_one_point';
    public const string POLYGON_VERTEX_COUNT = 'points.polygon_vertex_count';
    public const string OUT_OF_BOUNDS = 'points.out_of_bounds';
    public const string DUPLICATE_VERTEX = 'points.duplicate_vertex';
    public const string DEGENERATE = 'points.degenerate_polygon';
    public const string SELF_INTERSECTING = 'points.self_intersecting';

    /** Deux sommets plus proches que cela (un dix-millième de l'image) sont le même sommet. */
    private const float EPSILON = 1e-4;

    /**
     * @param list<array{x: float, y: float}> $points
     *
     * @return string|null code de violation, ou nul si la forme est valide
     */
    public static function violation(MapShape $shape, array $points): ?string
    {
        foreach ($points as $point) {
            if (!is_finite($point['x']) || !is_finite($point['y']) || $point['x'] < 0.0 || $point['x'] > 1.0 || $point['y'] < 0.0 || $point['y'] > 1.0) {
                return self::OUT_OF_BOUNDS;
            }
        }

        if (MapShape::Marker === $shape) {
            return 1 === \count($points) ? null : self::MARKER_POINT_COUNT;
        }

        $count = \count($points);
        if ($count < self::MIN_VERTICES || $count > self::MAX_VERTICES) {
            return self::POLYGON_VERTEX_COUNT;
        }

        for ($i = 0; $i < $count; ++$i) {
            for ($j = $i + 1; $j < $count; ++$j) {
                if (abs($points[$i]['x'] - $points[$j]['x']) < self::EPSILON && abs($points[$i]['y'] - $points[$j]['y']) < self::EPSILON) {
                    return self::DUPLICATE_VERTEX;
                }
            }
        }

        if (abs(self::signedArea($points)) < self::EPSILON * self::EPSILON) {
            return self::DEGENERATE;
        }

        // Deux côtés non adjacents ne se coupent pas (au plus 50 sommets : le test complet est bon marché).
        for ($i = 0; $i < $count; ++$i) {
            for ($j = $i + 1; $j < $count; ++$j) {
                if ($j === $i + 1 || (0 === $i && $j === $count - 1)) {
                    continue;
                }
                if (self::segmentsIntersect($points[$i], $points[($i + 1) % $count], $points[$j], $points[($j + 1) % $count])) {
                    return self::SELF_INTERSECTING;
                }
            }
        }

        return null;
    }

    /**
     * Point d'ancrage d'un élément (PLAN-07) : le point du marqueur, ou le centre de la boîte
     * englobante du polygone.
     *
     * @param list<array{x: float, y: float}> $points
     *
     * @return array{x: float, y: float}
     */
    public static function anchor(array $points): array
    {
        if ([] === $points) {
            return ['x' => 0.0, 'y' => 0.0];
        }
        $xs = array_column($points, 'x');
        $ys = array_column($points, 'y');

        return ['x' => (min($xs) + max($xs)) / 2, 'y' => (min($ys) + max($ys)) / 2];
    }

    /**
     * @param list<array{x: float, y: float}> $points
     */
    private static function signedArea(array $points): float
    {
        $area = 0.0;
        $count = \count($points);
        for ($i = 0; $i < $count; ++$i) {
            $next = $points[($i + 1) % $count];
            $area += $points[$i]['x'] * $next['y'] - $next['x'] * $points[$i]['y'];
        }

        return $area / 2;
    }

    /**
     * @param array{x: float, y: float} $a
     * @param array{x: float, y: float} $b
     * @param array{x: float, y: float} $c
     * @param array{x: float, y: float} $d
     */
    private static function segmentsIntersect(array $a, array $b, array $c, array $d): bool
    {
        $d1 = self::cross($c, $d, $a);
        $d2 = self::cross($c, $d, $b);
        $d3 = self::cross($a, $b, $c);
        $d4 = self::cross($a, $b, $d);

        if ((($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0))) {
            return true;
        }

        return (0.0 === $d1 && self::onSegment($c, $d, $a))
            || (0.0 === $d2 && self::onSegment($c, $d, $b))
            || (0.0 === $d3 && self::onSegment($a, $b, $c))
            || (0.0 === $d4 && self::onSegment($a, $b, $d));
    }

    /**
     * @param array{x: float, y: float} $o
     * @param array{x: float, y: float} $p
     * @param array{x: float, y: float} $q
     */
    private static function cross(array $o, array $p, array $q): float
    {
        return ($p['x'] - $o['x']) * ($q['y'] - $o['y']) - ($p['y'] - $o['y']) * ($q['x'] - $o['x']);
    }

    /**
     * @param array{x: float, y: float} $p
     * @param array{x: float, y: float} $q
     * @param array{x: float, y: float} $r
     */
    private static function onSegment(array $p, array $q, array $r): bool
    {
        return $r['x'] >= min($p['x'], $q['x']) && $r['x'] <= max($p['x'], $q['x']) && $r['y'] >= min($p['y'], $q['y']) && $r['y'] <= max($p['y'], $q['y']);
    }
}
