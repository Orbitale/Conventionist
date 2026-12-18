<?php

declare(strict_types=1);

namespace App\Tests\Schedule\Unit;

use App\Domain\Schedule\OverlapRule;
use App\Domain\Schedule\SlotSpan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PROG-R2 : chevauchement hiérarchique étage / salle / stand.
 */
final class OverlapRuleTest extends TestCase
{
    private const array FLOOR = ['floor'];
    private const array ROOM = ['floor', 'room'];
    private const array BOOTH = ['floor', 'room', 'booth'];
    private const array OTHER_BOOTH = ['floor', 'room', 'booth-2'];
    private const array OTHER_ROOM = ['floor', 'room-2'];

    /**
     * @param non-empty-list<string> $path
     */
    private static function slot(string $id, array $path, string $from, string $to, bool $exclusive = true): SlotSpan
    {
        return new SlotSpan($id, $path, new \DateTimeImmutable('2027-04-19 '.$from.' UTC'), new \DateTimeImmutable('2027-04-19 '.$to.' UTC'), $exclusive);
    }

    /**
     * @return iterable<string, array{SlotSpan, SlotSpan, bool}>
     */
    public static function cases(): iterable
    {
        yield 'même emplacement, horaires qui se recoupent' => [self::slot('a', self::ROOM, '10:00', '12:00'), self::slot('b', self::ROOM, '11:00', '13:00'), true];
        yield 'même emplacement, non exclusifs : chevauchent quand même' => [self::slot('a', self::ROOM, '10:00', '12:00', false), self::slot('b', self::ROOM, '11:00', '13:00', false), true];
        yield 'même emplacement, adjacents (fin = début)' => [self::slot('a', self::ROOM, '10:00', '12:00'), self::slot('b', self::ROOM, '12:00', '13:00'), false];
        yield 'même emplacement, l\'un contient l\'autre' => [self::slot('a', self::ROOM, '10:00', '14:00'), self::slot('b', self::ROOM, '11:00', '12:00'), true];
        yield 'salle exclusive et son stand' => [self::slot('a', self::ROOM, '10:00', '12:00'), self::slot('b', self::BOOTH, '11:00', '13:00'), true];
        yield 'stand et sa salle exclusive (ordre inverse)' => [self::slot('a', self::BOOTH, '11:00', '13:00'), self::slot('b', self::ROOM, '10:00', '12:00'), true];
        yield 'étage exclusif et un stand (petit-enfant)' => [self::slot('a', self::FLOOR, '10:00', '12:00'), self::slot('b', self::BOOTH, '11:00', '13:00'), true];
        yield 'étage non exclusif (jeu d\'enquête) et une salle' => [self::slot('a', self::FLOOR, '10:00', '18:00', false), self::slot('b', self::ROOM, '11:00', '13:00'), false];
        yield 'salle non exclusive et son stand exclusif' => [self::slot('a', self::ROOM, '10:00', '12:00', false), self::slot('b', self::BOOTH, '11:00', '13:00'), false];
        yield 'stand exclusif ne bloque pas sa salle non exclusive' => [self::slot('a', self::BOOTH, '10:00', '12:00'), self::slot('b', self::ROOM, '11:00', '13:00', false), false];
        yield 'deux stands frères' => [self::slot('a', self::BOOTH, '10:00', '12:00'), self::slot('b', self::OTHER_BOOTH, '10:00', '12:00'), false];
        yield 'deux salles du même étage' => [self::slot('a', self::ROOM, '10:00', '12:00'), self::slot('b', self::OTHER_ROOM, '10:00', '12:00'), false];
        yield 'salle exclusive et stand d\'une autre salle' => [self::slot('a', self::OTHER_ROOM, '10:00', '12:00'), self::slot('b', self::BOOTH, '10:00', '12:00'), false];
        yield 'salle exclusive et son stand, sans recoupement horaire' => [self::slot('a', self::ROOM, '10:00', '12:00'), self::slot('b', self::BOOTH, '12:00', '13:00'), false];
    }

    #[DataProvider('cases')]
    public function testOverlap(SlotSpan $a, SlotSpan $b, bool $expected): void
    {
        self::assertSame($expected, OverlapRule::overlaps($a, $b));
        self::assertSame($expected, OverlapRule::overlaps($b, $a), 'La règle est symétrique.');
    }

    public function testTimeIsComparedAsInstantsNotLocalHours(): void
    {
        // 10 h–11 h à Paris et 08 h–09 h UTC désignent le même instant en été.
        $paris = new SlotSpan('a', self::ROOM, new \DateTimeImmutable('2027-04-19 10:00', new \DateTimeZone('Europe/Paris')), new \DateTimeImmutable('2027-04-19 11:00', new \DateTimeZone('Europe/Paris')));
        $utc = self::slot('b', self::ROOM, '08:30', '09:30');

        self::assertTrue(OverlapRule::overlaps($paris, $utc));
    }

    public function testConflictsIgnoreTheCandidateItself(): void
    {
        $candidate = self::slot('a', self::ROOM, '10:00', '12:00');
        $existing = [$candidate, self::slot('b', self::BOOTH, '11:00', '11:30'), self::slot('c', self::OTHER_ROOM, '10:00', '12:00'), self::slot('d', self::FLOOR, '09:00', '10:30')];

        self::assertSame(['b', 'd'], array_map(static fn (SlotSpan $s): string => $s->id, OverlapRule::conflicts($candidate, $existing)));
    }

    public function testIsAbove(): void
    {
        self::assertTrue(self::slot('a', self::FLOOR, '10:00', '11:00')->isAbove(self::slot('b', self::BOOTH, '10:00', '11:00')));
        self::assertFalse(self::slot('a', self::BOOTH, '10:00', '11:00')->isAbove(self::slot('b', self::FLOOR, '10:00', '11:00')));
        self::assertFalse(self::slot('a', self::ROOM, '10:00', '11:00')->isAbove(self::slot('b', self::ROOM, '10:00', '11:00')));
    }
}
