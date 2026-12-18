<?php

declare(strict_types=1);

namespace App\Tests\Volunteer\Unit;

use App\Domain\Volunteer\ApplicationTransitions;
use App\Domain\Volunteer\AssignmentTransitions;
use App\Domain\Volunteer\Coverage;
use App\Domain\Volunteer\Period;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\VolunteerStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Règles pures du bénévolat : couverture, recoupements, disponibilités, états (FS §4.10, §4.11).
 */
final class VolunteerRulesTest extends TestCase
{
    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2027-04-19 '.$time, new \DateTimeZone('UTC'));
    }

    /**
     * @return array{id: string, postId: string, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable, minimum: int, assigned: int}
     */
    private static function shift(string $id, string $post, string $from, string $to, int $minimum, int $assigned): array
    {
        return ['id' => $id, 'postId' => $post, 'startsAt' => self::at($from), 'endsAt' => self::at($to), 'minimum' => $minimum, 'assigned' => $assigned];
    }

    /**
     * @return iterable<string, array{int, ?int, int, string}>
     */
    public static function statuses(): iterable
    {
        yield 'personne' => [2, 4, 0, Coverage::UNDERSTAFFED];
        yield 'juste sous le minimum' => [2, 4, 1, Coverage::UNDERSTAFFED];
        yield 'au minimum' => [2, 4, 2, Coverage::SUFFICIENT];
        yield 'au maximum' => [2, 4, 4, Coverage::FULL];
        yield 'minimum égal au maximum' => [2, 2, 2, Coverage::FULL];
        yield 'sans maximum, jamais complet' => [2, null, 50, Coverage::SUFFICIENT];
        yield 'aucun besoin' => [0, null, 0, Coverage::SUFFICIENT];
    }

    #[DataProvider('statuses')]
    public function testStatus(int $minimum, ?int $maximum, int $assigned, string $expected): void
    {
        self::assertSame($expected, Coverage::status($minimum, $maximum, $assigned));
    }

    public function testRoom(): void
    {
        self::assertTrue(Coverage::hasRoom(null, 1000));
        self::assertTrue(Coverage::hasRoom(2, 1));
        self::assertFalse(Coverage::hasRoom(2, 2));
        self::assertFalse(Coverage::hasRoom(0, 0));
    }

    public function testUnderstaffedShiftsAreFutureAndSorted(): void
    {
        $rows = Coverage::understaffed([
            self::shift('fini', 'p', '06:00', '08:00', 2, 0),
            self::shift('tard', 'p', '15:00', '16:00', 1, 0),
            self::shift('petit manque', 'p', '12:00', '13:00', 2, 1),
            self::shift('grand manque', 'q', '12:00', '13:00', 3, 0),
            self::shift('pourvu', 'p', '12:00', '13:00', 1, 1),
            self::shift('en cours', 'p', '09:00', '11:00', 1, 0),
        ], self::at('10:00'));

        self::assertSame(['en cours', 'grand manque', 'petit manque', 'tard'], array_column($rows, 'id'));
    }

    public function testSlicesSumOverlappingShiftsOfOnePost(): void
    {
        $slices = Coverage::slices([
            self::shift('a', 'accueil', '09:00', '10:00', 2, 1),
            self::shift('b', 'accueil', '09:30', '10:30', 1, 1),
            self::shift('c', 'buvette', '09:15', '09:45', 1, 0),
        ]);

        self::assertSame([
            ['accueil', '09:00', 2, 1],
            ['accueil', '09:30', 3, 2],
            ['accueil', '10:00', 1, 1],
            ['buvette', '09:00', 1, 0],
            ['buvette', '09:30', 1, 0],
        ], array_map(static fn (array $s): array => [$s['postId'], $s['startsAt']->format('H:i'), $s['needed'], $s['filled']], $slices));
    }

    public function testSlicesAreLimitedToTheRequestedPeriod(): void
    {
        $slices = Coverage::slices([self::shift('a', 'accueil', '08:00', '12:00', 1, 0)], self::at('09:00'), self::at('10:00'));

        self::assertSame(['09:00', '09:30'], array_map(static fn (array $s): string => $s['startsAt']->format('H:i'), $slices));
    }

    public function testAdjacentPeriodsDoNotOverlap(): void
    {
        self::assertFalse(Period::overlaps(self::at('09:00'), self::at('10:00'), self::at('10:00'), self::at('11:00')));
        self::assertTrue(Period::overlaps(self::at('09:00'), self::at('10:01'), self::at('10:00'), self::at('11:00')));
        self::assertTrue(Period::overlaps(self::at('09:00'), self::at('12:00'), self::at('10:00'), self::at('11:00')));
    }

    public function testAvailability(): void
    {
        $range = static fn (string $from, string $to): array => [self::at($from), self::at($to)];

        self::assertTrue(Period::isAvailable([], self::at('09:00'), self::at('10:00')), 'Rien de déclaré : aucune contrainte.');
        self::assertTrue(Period::isAvailable([$range('08:00', '12:00')], self::at('09:00'), self::at('10:00')));
        self::assertTrue(Period::isAvailable([$range('10:00', '12:00'), $range('08:00', '10:00')], self::at('09:00'), self::at('11:00')), 'Plages bout à bout.');
        self::assertFalse(Period::isAvailable([$range('08:00', '10:00'), $range('10:30', '12:00')], self::at('09:00'), self::at('11:00')), 'Un trou.');
        self::assertFalse(Period::isAvailable([$range('08:00', '09:30')], self::at('09:00'), self::at('10:00')));
        self::assertFalse(Period::isAvailable([$range('09:30', '12:00')], self::at('09:00'), self::at('10:00')));
    }

    public function testHostWindow(): void
    {
        $in = static fn (string $now): bool => Period::inHostWindow(self::at('12:00'), self::at('14:00'), self::at($now));

        self::assertFalse($in('09:59:59'));
        self::assertTrue($in('10:00'));
        self::assertTrue($in('16:00'));
        self::assertFalse($in('16:00:01'));
    }

    public function testUrgentResignation(): void
    {
        $shift = [self::at('12:00'), self::at('14:00')];

        self::assertFalse(Period::isUrgentResignation($shift[0], $shift[1], self::at('12:00')->modify('-1 day')));
        self::assertTrue(Period::isUrgentResignation($shift[0], $shift[1], self::at('12:01')->modify('-1 day')));
        self::assertTrue(Period::isUrgentResignation($shift[0], $shift[1], self::at('13:00')), 'Créneau commencé.');
        self::assertFalse(Period::isUrgentResignation($shift[0], $shift[1], self::at('14:00')), 'Créneau fini.');
    }

    public function testHoursAndViolations(): void
    {
        self::assertSame(2.25, Period::hours([[self::at('09:00'), self::at('10:00')], [self::at('10:00'), self::at('11:15')]]));
        self::assertSame(0.0, Period::hours([]));
        self::assertSame('range.invalid', Period::violation(self::at('09:00'), self::at('09:00')));
        self::assertNull(Period::violation(self::at('09:00'), self::at('09:00')->modify('+7 days')));
        self::assertSame('range.too_long', Period::violation(self::at('09:00'), self::at('09:01')->modify('+7 days')));
    }

    /**
     * @return iterable<string, array{AssignmentStatus, bool, bool, bool, bool, bool, bool}>
     */
    public static function assignmentStates(): iterable
    {
        //                                          active  retirer arrivée départ  absent  corriger
        yield 'affectée' => [AssignmentStatus::Assigned, true, true, true, false, true, false];
        yield 'présente' => [AssignmentStatus::Present, true, false, false, true, false, true];
        yield 'terminée' => [AssignmentStatus::Done, true, false, false, false, false, true];
        yield 'absente' => [AssignmentStatus::Absent, false, false, false, false, false, true];
        yield 'désistée' => [AssignmentStatus::Resigned, false, false, false, false, false, false];
        yield 'retirée' => [AssignmentStatus::Removed, false, false, false, false, false, false];
    }

    #[DataProvider('assignmentStates')]
    public function testAssignmentTransitions(AssignmentStatus $status, bool $active, bool $end, bool $checkIn, bool $checkOut, bool $absent, bool $reset): void
    {
        self::assertSame([$active, $end, $checkIn, $checkOut, $absent, $reset], [
            AssignmentTransitions::isActive($status), AssignmentTransitions::canEnd($status), AssignmentTransitions::canCheckIn($status),
            AssignmentTransitions::canCheckOut($status), AssignmentTransitions::canMarkAbsent($status), AssignmentTransitions::canReset($status),
        ]);
    }

    /**
     * @return iterable<string, array{VolunteerStatus, bool, bool, bool, bool, bool}>
     */
    public static function applicationStates(): iterable
    {
        //                                                      active accepter refuser remettre retirer
        yield 'à confirmer' => [VolunteerStatus::PendingConfirmation, true, false, false, false, true];
        yield 'en attente' => [VolunteerStatus::Pending, true, true, true, false, true];
        yield 'acceptée' => [VolunteerStatus::Accepted, true, false, true, true, true];
        yield 'refusée' => [VolunteerStatus::Declined, false, false, false, true, false];
        yield 'retirée' => [VolunteerStatus::Withdrawn, false, false, false, false, false];
    }

    #[DataProvider('applicationStates')]
    public function testApplicationTransitions(VolunteerStatus $status, bool $active, bool $accept, bool $decline, bool $reset, bool $withdraw): void
    {
        self::assertSame([$active, $accept, $decline, $reset, $withdraw, $active], [
            ApplicationTransitions::isActive($status), ApplicationTransitions::canAccept($status), ApplicationTransitions::canDecline($status),
            ApplicationTransitions::canReset($status), ApplicationTransitions::canWithdraw($status), ApplicationTransitions::isEditable($status),
        ]);
    }
}
