<?php

declare(strict_types=1);

namespace App\Tests\Schedule\Unit;

use App\Domain\Schedule\EventDays;
use PHPUnit\Framework\TestCase;

/**
 * PROG-R4, PUB-03, RT-01 : découpage par jour dans le fuseau de l'évènement, autour de minuit et
 * des changements d'heure.
 */
final class EventDaysTest extends TestCase
{
    private const string PARIS = 'Europe/Paris';

    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    public function testDayOfUsesTheEventTimezoneNotUtc(): void
    {
        // 22 h 30 UTC en été = 00 h 30 le lendemain à Paris.
        self::assertSame('2027-04-20', EventDays::dayOf(self::utc('2027-04-19 22:30'), self::PARIS));
        self::assertSame('2027-04-19', EventDays::dayOf(self::utc('2027-04-19 21:59'), self::PARIS));
        self::assertSame('2027-04-19', EventDays::dayOf(self::utc('2027-04-19 22:30'), 'UTC'));
        // À l'ouest, le jour local est encore la veille.
        self::assertSame('2027-04-18', EventDays::dayOf(self::utc('2027-04-19 02:00'), 'America/New_York'));
    }

    public function testDaysOfAMultiDayEvent(): void
    {
        self::assertSame(['2027-04-19', '2027-04-20', '2027-04-21'], EventDays::days(self::utc('2027-04-19 10:00'), self::utc('2027-04-21 10:00'), self::PARIS));
    }

    public function testAnEventEndingAtLocalMidnightDoesNotOpenTheNextDay(): void
    {
        // Fin à 00 h 00 heure de Paris le 20 = 22 h 00 UTC le 19.
        self::assertSame(['2027-04-19'], EventDays::days(self::utc('2027-04-19 08:00'), self::utc('2027-04-19 22:00'), self::PARIS));
        self::assertSame(['2027-04-19', '2027-04-20'], EventDays::days(self::utc('2027-04-19 08:00'), self::utc('2027-04-19 22:01'), self::PARIS));
    }

    public function testASessionCrossingMidnightBelongsToTheDayItStarts(): void
    {
        $startsAt = new \DateTimeImmutable('2027-04-19 23:00', new \DateTimeZone(self::PARIS));

        self::assertTrue(EventDays::startsOn($startsAt, '2027-04-19', self::PARIS));
        self::assertFalse(EventDays::startsOn($startsAt, '2027-04-20', self::PARIS));
        // Le même instant est déjà « demain » à Tokyo.
        self::assertTrue(EventDays::startsOn($startsAt, '2027-04-20', 'Asia/Tokyo'));
    }

    public function testBoundsOfAnOrdinaryDay(): void
    {
        [$from, $to] = EventDays::bounds('2027-04-19', self::PARIS);

        self::assertEquals(self::utc('2027-04-18 22:00'), $from);
        self::assertEquals(self::utc('2027-04-19 22:00'), $to);
        self::assertSame(24 * 3600, $to->getTimestamp() - $from->getTimestamp());
    }

    public function testTheSpringForwardDayLasts23Hours(): void
    {
        // Dimanche 28 mars 2027 : à 2 h il est 3 h.
        [$from, $to] = EventDays::bounds('2027-03-28', self::PARIS);

        self::assertEquals(self::utc('2027-03-27 23:00'), $from);
        self::assertEquals(self::utc('2027-03-28 22:00'), $to);
        self::assertSame(23 * 3600, $to->getTimestamp() - $from->getTimestamp());
    }

    public function testTheFallBackDayLasts25Hours(): void
    {
        // Dimanche 31 octobre 2027 : à 3 h il est 2 h.
        [$from, $to] = EventDays::bounds('2027-10-31', self::PARIS);

        self::assertEquals(self::utc('2027-10-30 22:00'), $from);
        self::assertEquals(self::utc('2027-10-31 23:00'), $to);
        self::assertSame(25 * 3600, $to->getTimestamp() - $from->getTimestamp());
    }

    public function testDaysAcrossADaylightSavingChange(): void
    {
        self::assertSame(['2027-03-27', '2027-03-28', '2027-03-29'], EventDays::days(self::utc('2027-03-27 09:00'), self::utc('2027-03-29 16:00'), self::PARIS));
    }

    public function testLocalInstant(): void
    {
        self::assertEquals(self::utc('2027-04-19 08:00'), EventDays::localInstant('2027-04-19', '10:00', self::PARIS));
        self::assertEquals(self::utc('2027-01-19 09:00'), EventDays::localInstant('2027-01-19', '10:00', self::PARIS));
    }

    public function testANonexistentLocalHourIsRefused(): void
    {
        // 02 h 30 n'existe pas le jour du passage à l'heure d'été.
        self::assertNull(EventDays::localInstant('2027-03-28', '02:30', self::PARIS));
        self::assertNotNull(EventDays::localInstant('2027-03-28', '03:00', self::PARIS));
        self::assertNotNull(EventDays::localInstant('2027-03-28', '01:59', self::PARIS));
    }

    public function testARepeatedLocalHourTakesTheFirstOccurrence(): void
    {
        // 02 h 30 existe deux fois le jour du retour à l'heure d'hiver : la première (heure d'été) est retenue.
        self::assertEquals(self::utc('2027-10-31 00:30'), EventDays::localInstant('2027-10-31', '02:30', self::PARIS));
    }

    public function testInvalidDaysAndTimes(): void
    {
        self::assertFalse(EventDays::isValidDay('2027-02-30'));
        self::assertFalse(EventDays::isValidDay('19/04/2027'));
        self::assertFalse(EventDays::isValidDay(''));
        self::assertTrue(EventDays::isValidDay('2028-02-29'));
        self::assertNull(EventDays::localInstant('2027-04-19', '24:00', self::PARIS));
        self::assertNull(EventDays::localInstant('2027-04-19', '9:00', self::PARIS));
        self::assertNull(EventDays::localInstant('2027-13-01', '09:00', self::PARIS));

        $this->expectException(\InvalidArgumentException::class);
        EventDays::bounds('demain', self::PARIS);
    }

    public function testKeepLocalTimeWhenTheTimezoneChanges(): void
    {
        // 14 h à Paris devient 14 h à Montréal : l'instant change, l'heure affichée reste.
        $moved = EventDays::keepLocalTime(self::utc('2027-04-19 12:00'), self::PARIS, 'America/Toronto');

        self::assertSame('2027-04-19 14:00', $moved->setTimezone(new \DateTimeZone('America/Toronto'))->format('Y-m-d H:i'));
        self::assertEquals(self::utc('2027-04-19 18:00'), $moved);
    }
}
