<?php

declare(strict_types=1);

namespace App\Tests\Venue\Unit;

use App\Domain\Venue\Numbering\MapNumbering;
use App\Domain\Venue\Numbering\PlacedElement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-07 : numérotation « raisonnablement accessible » d'un plan — haut → bas, gauche → droite,
 * étage, puis salle, puis stands de la salle.
 */
final class MapNumberingTest extends TestCase
{
    /**
     * Plan de référence : un étage placé, deux salles, deux stands dans la salle Ada.
     *
     * @return list<PlacedElement>
     */
    private static function referencePlan(): array
    {
        return [
            new PlacedElement('e-booth-1', 'booth-1', ['room-ada', 'floor'], 0, 2, 0.80, 0.50),
            new PlacedElement('e-room-ada', 'room-ada', ['floor'], 0, 1, 0.70, 0.12),
            new PlacedElement('e-floor', 'floor', [], 0, 0, 0.50, 0.90),
            new PlacedElement('e-booth-2', 'booth-2', ['room-ada', 'floor'], 0, 3, 0.75, 0.30),
            new PlacedElement('e-room-grace', 'room-grace', ['floor'], 0, 4, 0.20, 0.11),
        ];
    }

    public function testReferencePlanIsNumberedFloorThenRoomsThenTheirBooths(): void
    {
        self::assertSame([
            'e-floor' => 1,        // l'étage d'abord, même placé en bas de l'image
            'e-room-grace' => 2,   // même bande que la salle Ada (y ≈ 0,11 et 0,12), plus à gauche
            'e-room-ada' => 3,
            'e-booth-2' => 4,      // stands de la salle Ada, du haut vers le bas
            'e-booth-1' => 5,
        ], MapNumbering::renumber(self::referencePlan()));
    }

    public function testResultIsAPermutationOfOneToN(): void
    {
        $numbers = array_values(MapNumbering::renumber(self::referencePlan()));
        sort($numbers);
        self::assertSame([1, 2, 3, 4, 5], $numbers);
    }

    public function testResultDoesNotDependOnInputOrder(): void
    {
        $expected = MapNumbering::renumber(self::referencePlan());
        $plan = self::referencePlan();
        for ($i = 0; $i < 20; ++$i) {
            mt_srand($i);
            shuffle($plan);
            $actual = MapNumbering::renumber($plan);
            ksort($actual);
            $sorted = $expected;
            ksort($sorted);
            self::assertSame($sorted, $actual);
        }
        mt_srand();
    }

    public function testBoothsFollowTheirRoomEvenWhenTheRoomIsNotTheFirst(): void
    {
        // Sans étage placé : les salles sont les racines ; un stand suit sa salle, pas sa position seule.
        $numbers = MapNumbering::renumber([
            new PlacedElement('e-a', 'room-a', ['floor'], 0, 1, 0.1, 0.5),
            new PlacedElement('e-a1', 'booth-a1', ['room-a', 'floor'], 0, 2, 0.9, 0.05),
            new PlacedElement('e-b', 'room-b', ['floor'], 0, 3, 0.9, 0.1),
        ]);
        self::assertSame(['e-b' => 1, 'e-a' => 2, 'e-a1' => 3], $numbers);
    }

    public function testBoothOfAnUnplacedRoomHangsToTheNearestPlacedAncestor(): void
    {
        $numbers = MapNumbering::renumber([
            new PlacedElement('e-floor', 'floor', [], 0, 0, 0.5, 0.5),
            new PlacedElement('e-booth', 'booth', ['room-unplaced', 'floor'], 0, 2, 0.1, 0.1),
            new PlacedElement('e-room', 'room', ['floor'], 0, 3, 0.9, 0.9),
        ]);
        self::assertSame(['e-floor' => 1, 'e-booth' => 2, 'e-room' => 3], $numbers);
    }

    public function testFloorsComeInLayoutOrder(): void
    {
        $numbers = MapNumbering::renumber([
            new PlacedElement('e-up', 'room-up', ['floor-1'], 1, 5, 0.1, 0.1),
            new PlacedElement('e-down', 'room-down', ['floor-0'], 0, 1, 0.9, 0.9),
        ]);
        self::assertSame(['e-down' => 1, 'e-up' => 2], $numbers);
    }

    public function testTiesAreBrokenByLayoutRankThenIdentifier(): void
    {
        $numbers = MapNumbering::renumber([
            new PlacedElement('e-z', 'room-1', ['floor'], 0, 1, 0.5, 0.5),
            new PlacedElement('e-a', 'room-2', ['floor'], 0, 2, 0.5, 0.5),
        ]);
        self::assertSame(['e-z' => 1, 'e-a' => 2], $numbers);
    }

    public function testEmptyPlan(): void
    {
        self::assertSame([], MapNumbering::renumber([]));
    }

    /**
     * @return iterable<string, array{float, int}>
     */
    public static function bands(): iterable
    {
        yield 'haut' => [0.0, 0];
        yield 'juste sous une limite' => [0.0499, 0];
        yield 'limite de bande' => [0.05, 1];
        yield '0,15 (valeur binaire inexacte)' => [0.15, 3];
        yield 'bas' => [0.999, 19];
        yield 'bord inférieur' => [1.0, 20];
    }

    #[DataProvider('bands')]
    public function testBand(float $y, int $expected): void
    {
        self::assertSame($expected, MapNumbering::band($y));
    }

    public function testSmallestFreeNumber(): void
    {
        self::assertSame(1, MapNumbering::smallestFree([]));
        self::assertSame(2, MapNumbering::smallestFree([1, 3, null, 7]));
        self::assertSame(4, MapNumbering::smallestFree([3, 2, 1]));
        self::assertNull(MapNumbering::smallestFree(range(1, MapNumbering::MAX)));
    }
}
