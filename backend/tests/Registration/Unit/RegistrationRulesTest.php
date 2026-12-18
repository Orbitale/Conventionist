<?php

declare(strict_types=1);

namespace App\Tests\Registration\Unit;

use App\Domain\Registration\Companions;
use App\Domain\Registration\PendingSeats;
use App\Domain\Registration\PersonLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegistrationRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{int|null, int|null}>
     */
    public static function provideCapacities(): iterable
    {
        yield 'illimitée' => [null, null];
        yield 'petite jauge : 2 places' => [5, 2];
        yield 'juste sous 20 % utiles' => [14, 2];
        yield '20 % de 15' => [15, 3];
        yield '20 % de 100' => [100, 20];
    }

    #[DataProvider('provideCapacities')]
    public function testPendingSeatsAreTheGreaterOfTwoOrTwentyPercent(?int $capacity, ?int $limit): void
    {
        self::assertSame($limit, PendingSeats::limit($capacity));
    }

    public function testPendingSeatsNeverExceedTheLimit(): void
    {
        self::assertTrue(PendingSeats::allows(12, 0, 2));
        self::assertTrue(PendingSeats::allows(12, 1, 1));
        self::assertFalse(PendingSeats::allows(12, 1, 2));
        self::assertFalse(PendingSeats::allows(12, 0, 3));
        self::assertTrue(PendingSeats::allows(null, 500, 10));
    }

    public function testOnePendingRequestPerClientAndSessionThreePerEvent(): void
    {
        self::assertTrue(PendingSeats::clientAllowed(0, 2));
        self::assertFalse(PendingSeats::clientAllowed(1, 1));
        self::assertFalse(PendingSeats::clientAllowed(0, 3));
    }

    public function testTheTwentyFirstRegistrationIsRefused(): void
    {
        self::assertTrue(PersonLimit::canRegister(19));
        self::assertFalse(PersonLimit::canRegister(20));
    }

    /**
     * @return iterable<string, array{list<array{string, string, int}>, int}>
     */
    public static function provideHeldSeats(): iterable
    {
        yield 'rien' => [[], 0];
        yield 'séance avant, contiguë' => [[['12:00', '14:00', 4]], 0];
        yield 'séance après, contiguë' => [[['16:00', '18:00', 4]], 0];
        yield 'même horaire' => [[['14:00', '16:00', 3]], 3];
        yield 'commencée avant' => [[['13:00', '15:00', 2]], 2];
        yield 'deux séances simultanées' => [[['14:00', '16:00', 2], ['15:00', '17:00', 1]], 3];
        yield 'deux séances successives ne s\'additionnent pas' => [[['14:00', '15:00', 2], ['15:00', '16:00', 3]], 3];
    }

    /**
     * @param list<array{string, string, int}> $held
     */
    #[DataProvider('provideHeldSeats')]
    public function testSeatsHeldAtTheSameInstant(array $held, int $peak): void
    {
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable('2027-05-08 '.$time);

        self::assertSame($peak, PersonLimit::peak($at('14:00'), $at('16:00'), array_map(static fn (array $h): array => [$at($h[0]), $at($h[1]), $h[2]], $held)));
    }

    public function testCompanionNames(): void
    {
        self::assertSame(['Camille', 'Dominique'], Companions::clean([' Camille ', '', '  ', 'Dominique', 12]));
        self::assertNull(Companions::error([], 1));
        self::assertNull(Companions::error(['Camille'], 2));
        self::assertSame('companions.too_many', Companions::error(['Camille'], 1));
        self::assertSame('name.forbidden', Companions::error(['voir https://spam.example'], 2));
    }
}
