<?php

declare(strict_types=1);

namespace App\Tests\Schedule\Unit;

use App\Domain\Schedule\CsvCell;
use App\Domain\Schedule\Seats;
use App\Domain\Schedule\SlotSeries;
use PHPUnit\Framework\TestCase;

/**
 * PROG-03 (séries), INS-02 / PROG-07 (jauge), SEC-08 (cellules CSV).
 */
final class SlotSeriesTest extends TestCase
{
    private const string PARIS = 'Europe/Paris';

    /**
     * @param list<array{\DateTimeImmutable, \DateTimeImmutable}> $periods
     *
     * @return list<string>
     */
    private static function local(array $periods): array
    {
        $zone = new \DateTimeZone(self::PARIS);

        return array_map(static fn (array $p): string => $p[0]->setTimezone($zone)->format('d H:i').'–'.$p[1]->setTimezone($zone)->format('H:i'), $periods);
    }

    public function testSeriesWithBreaks(): void
    {
        $periods = SlotSeries::plan(['2027-04-19', '2027-04-20'], '10:00', '13:00', 60, 30, self::PARIS);

        self::assertSame(['19 10:00–11:00', '19 11:30–12:30', '20 10:00–11:00', '20 11:30–12:30'], self::local($periods));
    }

    public function testTheLastSlotMayEndExactlyAtTheEndOfTheRange(): void
    {
        self::assertSame(['19 10:00–11:00', '19 11:00–12:00'], self::local(SlotSeries::plan(['2027-04-19'], '10:00', '12:00', 60, 0, self::PARIS)));
        self::assertSame([], SlotSeries::plan(['2027-04-19'], '10:00', '10:30', 60, 0, self::PARIS));
    }

    public function testDurationsAreRealTimeOnADaylightSavingDay(): void
    {
        // Le 28 mars 2027, 01 h–04 h ne dure que 2 heures réelles : deux créneaux d'une heure, pas trois.
        $periods = SlotSeries::plan(['2027-03-28'], '01:00', '04:00', 60, 0, self::PARIS);

        self::assertSame(['28 01:00–03:00', '28 03:00–04:00'], self::local($periods));
        self::assertSame(3600, $periods[0][1]->getTimestamp() - $periods[0][0]->getTimestamp());
    }

    public function testANonexistentHourIsRefused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage(SlotSeries::NONEXISTENT_TIME);
        SlotSeries::plan(['2027-03-28'], '02:30', '06:00', 60, 0, self::PARIS);
    }

    public function testAnEmptyRangeIsRefused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage(SlotSeries::EMPTY_RANGE);
        SlotSeries::plan(['2027-04-19'], '12:00', '10:00', 60, 0, self::PARIS);
    }

    public function testSeats(): void
    {
        self::assertNull(Seats::left(null, 40), 'Jauge vide = illimitée.');
        self::assertSame(3, Seats::left(12, 9));
        self::assertSame(0, Seats::left(12, 14), 'Jamais négatif.');
        self::assertFalse(Seats::isFull(null, 1000));
        self::assertTrue(Seats::isFull(12, 12));
        self::assertFalse(Seats::isFull(12, 11));
        self::assertTrue(Seats::capacityAllowed(12, 12));
        self::assertFalse(Seats::capacityAllowed(11, 12), 'PROG-07 : pas sous les places prises.');
        self::assertTrue(Seats::capacityAllowed(null, 12));
        self::assertSame(4, Seats::groupSize(10, 4), 'Plafonnée à la jauge.');
        self::assertSame(10, Seats::groupSize(10, null));
        self::assertSame(1, Seats::groupSize(10, 0));
        $now = new \DateTimeImmutable('2027-04-19 10:00 UTC');
        self::assertTrue(Seats::hasStarted($now, $now));
        self::assertFalse(Seats::hasStarted($now->modify('+1 second'), $now));
    }

    public function testCsvCellsAreNeutralized(): void
    {
        foreach (['=1+1', '+33 6 12', '-2', '@SUM(A1)', "\tx", "\rx"] as $dangerous) {
            self::assertSame("'".$dangerous, CsvCell::safe($dangerous));
        }
        self::assertSame('Tournoi = fun', CsvCell::safe('Tournoi = fun'));
        self::assertSame('', CsvCell::safe(null));
        self::assertSame('12', CsvCell::safe(12));
        self::assertSame("\"'=HYPERLINK(\"\"http://x\"\")\",\"a,b\",\"\"\r\n", CsvCell::line(['=HYPERLINK("http://x")', 'a,b', null]));
    }
}
