<?php

declare(strict_types=1);

namespace App\Tests\Event\Unit;

use App\Domain\Event\EventLifecycle;
use App\Domain\Event\HostOverlapRule;
use App\Domain\Event\ManagerRemovalRule;
use App\Domain\Event\PublicationChecklistRule;
use App\Domain\Event\ShiftStaffing;
use App\Domain\Event\Slug;
use App\Entity\Enum\EventStatus;
use PHPUnit\Framework\TestCase;

/**
 * États d'un évènement (FS §4.5), listes de contrôle (EVT-06, EVT-14), alertes (EVT-10),
 * gestionnaires (ROL-04).
 */
final class EventRulesTest extends TestCase
{
    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    public function testTransitions(): void
    {
        self::assertTrue(EventLifecycle::canPublish(EventStatus::Draft));
        self::assertFalse(EventLifecycle::canPublish(EventStatus::Published));
        self::assertFalse(EventLifecycle::canPublish(EventStatus::Archived));

        self::assertTrue(EventLifecycle::canUnpublish(EventStatus::Published));
        self::assertFalse(EventLifecycle::canUnpublish(EventStatus::Draft));

        self::assertTrue(EventLifecycle::canArchive(EventStatus::Draft));
        self::assertTrue(EventLifecycle::canArchive(EventStatus::Published));
        self::assertFalse(EventLifecycle::canArchive(EventStatus::Archived));

        self::assertTrue(EventLifecycle::canUnarchive(EventStatus::Archived));
        self::assertFalse(EventLifecycle::canUnarchive(EventStatus::Published));
        self::assertSame(EventStatus::Draft, EventLifecycle::afterUnarchive(), 'Jamais republié sans action explicite.');

        self::assertTrue(EventLifecycle::canDelete(EventStatus::Draft));
        self::assertFalse(EventLifecycle::canDelete(EventStatus::Published));
        self::assertFalse(EventLifecycle::canDelete(EventStatus::Archived));

        self::assertTrue(EventLifecycle::isReadOnly(EventStatus::Archived));
        self::assertFalse(EventLifecycle::isReadOnly(EventStatus::Draft));
    }

    public function testPublicVisibility(): void
    {
        self::assertTrue(EventLifecycle::isPublic(EventStatus::Published));
        self::assertFalse(EventLifecycle::isPublic(EventStatus::Draft));
        self::assertFalse(EventLifecycle::isPublic(EventStatus::Archived));

        // SEC-25 : une séance n'est publique que si l'évènement ET le programme sont publiés.
        self::assertTrue(EventLifecycle::isSchedulePublic(EventStatus::Published, true));
        self::assertFalse(EventLifecycle::isSchedulePublic(EventStatus::Published, false));
        self::assertFalse(EventLifecycle::isSchedulePublic(EventStatus::Draft, true));
        self::assertFalse(EventLifecycle::isSchedulePublic(EventStatus::Archived, true));
    }

    public function testFinishedAndScopes(): void
    {
        $end = self::at('2027-04-21 10:00');

        self::assertFalse(EventLifecycle::isFinished($end, self::at('2027-04-21 09:59:59')));
        self::assertTrue(EventLifecycle::isFinished($end, $end));

        self::assertSame(EventLifecycle::UPCOMING, EventLifecycle::scope(EventStatus::Published, $end, self::at('2027-04-20 10:00')));
        self::assertSame(EventLifecycle::PAST, EventLifecycle::scope(EventStatus::Published, $end, self::at('2027-04-22 10:00')));
        self::assertSame(EventLifecycle::DRAFT, EventLifecycle::scope(EventStatus::Draft, $end, self::at('2027-04-22 10:00')));
        self::assertSame(EventLifecycle::ARCHIVED, EventLifecycle::scope(EventStatus::Archived, $end, self::at('2027-04-20 10:00')));
    }

    public function testEffectiveOpenings(): void
    {
        $end = self::at('2027-04-21 10:00');
        $now = self::at('2027-04-01 10:00');

        self::assertTrue(EventLifecycle::isOpenUntil(true, null, $end, $now));
        self::assertFalse(EventLifecycle::isOpenUntil(false, null, $end, $now));
        self::assertTrue(EventLifecycle::isOpenUntil(true, $now, $end, $now), 'La date limite est incluse.');
        self::assertFalse(EventLifecycle::isOpenUntil(true, $now->modify('-1 second'), $end, $now));
        self::assertFalse(EventLifecycle::isOpenUntil(true, null, $end, $end), 'Clos une fois l\'évènement terminé.');

        self::assertTrue(EventLifecycle::isOpenFrom(true, null, $end, $now));
        self::assertTrue(EventLifecycle::isOpenFrom(true, $now, $end, $now));
        self::assertFalse(EventLifecycle::isOpenFrom(true, $now->modify('+1 second'), $end, $now));
        self::assertFalse(EventLifecycle::isOpenFrom(false, $now->modify('-1 day'), $end, $now));
        self::assertFalse(EventLifecycle::isOpenFrom(true, null, $end, $end->modify('+1 hour')));
    }

    public function testPublicationChecklist(): void
    {
        $start = self::at('2027-04-19 10:00');
        $complete = PublicationChecklistRule::eventItems(true, $start, $start->modify('+1 day'), '<p>Bienvenue</p>', true);

        self::assertSame(['venue_set', 'dates_consistent', 'description_set', 'slug_available'], array_keys($complete));
        self::assertTrue(PublicationChecklistRule::isComplete($complete));

        $incomplete = PublicationChecklistRule::eventItems(true, $start, $start, '<p> &nbsp; </p>', false);
        self::assertSame(['venue_set' => true, 'dates_consistent' => false, 'description_set' => false, 'slug_available' => false], $incomplete);
        self::assertFalse(PublicationChecklistRule::isComplete($incomplete));

        self::assertSame(['visible_session' => false], PublicationChecklistRule::scheduleItems(0));
        self::assertSame(['visible_session' => true], PublicationChecklistRule::scheduleItems(3));
        self::assertFalse(PublicationChecklistRule::hasText(null));
        self::assertFalse(PublicationChecklistRule::hasText('<p><br></p>'));
        self::assertTrue(PublicationChecklistRule::hasText('<p>x</p>'));
    }

    /**
     * @param list<string> $hosts
     *
     * @return array{id: string, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable, hosts: list<string>}
     */
    private static function session(string $id, string $from, string $to, array $hosts): array
    {
        return ['id' => $id, 'startsAt' => self::at('2027-04-19 '.$from), 'endsAt' => self::at('2027-04-19 '.$to), 'hosts' => $hosts];
    }

    public function testHostOverlap(): void
    {
        $overlaps = HostOverlapRule::detect([
            self::session('s3', '16:00', '18:00', ['ana']),            // adjacente à s1 : pas de recoupement
            self::session('s1', '14:00', '16:00', ['ana', 'bob']),
            self::session('s2', '15:00', '17:00', ['ana', 'zoe']),     // recoupe s1 (ana) et s3 (ana)
            self::session('s4', '14:00', '16:00', ['carl']),           // même horaire, autre animateur
            self::session('s5', '14:30', '15:30', []),                 // activité de l'organisation : aucun compte
        ]);

        self::assertSame([
            ['host' => 'ana', 'first' => 's1', 'second' => 's2'],
            ['host' => 'ana', 'first' => 's2', 'second' => 's3'],
        ], $overlaps);
        self::assertSame([], HostOverlapRule::detect([]));
    }

    public function testShiftStaffing(): void
    {
        self::assertSame(2, ShiftStaffing::missing(3, 1));
        self::assertSame(0, ShiftStaffing::missing(1, 4));
        self::assertSame(0, ShiftStaffing::missing(0, 0));

        // 2 manquants × 1 h 30 + 1 manquant × 20 min = 3,33 h.
        self::assertSame(3.33, ShiftStaffing::hoursToFill([
            ['minimum' => 3, 'assigned' => 1, 'startsAt' => self::at('2027-04-19 10:00'), 'endsAt' => self::at('2027-04-19 11:30')],
            ['minimum' => 1, 'assigned' => 0, 'startsAt' => self::at('2027-04-19 10:00'), 'endsAt' => self::at('2027-04-19 10:20')],
            ['minimum' => 1, 'assigned' => 2, 'startsAt' => self::at('2027-04-19 10:00'), 'endsAt' => self::at('2027-04-19 18:00')],
        ]));
    }

    public function testManagerRemoval(): void
    {
        $now = self::at('2027-03-20 10:00');
        $old = $now->modify('-30 days');
        $recent = $now->modify('-2 days');

        self::assertSame(ManagerRemovalRule::LAST_MANAGER, ManagerRemovalRule::refusal($old, $old, 1, $now));
        self::assertSame(ManagerRemovalRule::LAST_MANAGER, ManagerRemovalRule::refusal(null, $old, 1, $now), 'Même pour un super-administrateur.');
        self::assertSame(ManagerRemovalRule::TOO_RECENT, ManagerRemovalRule::refusal($recent, $old, 2, $now));
        self::assertNull(ManagerRemovalRule::refusal($recent, $recent->modify('+1 hour'), 2, $now), 'Un récent retire un plus récent.');
        self::assertNull(ManagerRemovalRule::refusal($recent, $recent, 2, $now), 'Un récent se retire lui-même.');
        self::assertNull(ManagerRemovalRule::refusal($now->modify('-7 days'), $old, 2, $now), 'Sept jours révolus.');
        self::assertNull(ManagerRemovalRule::refusal($old, $old->modify('-1 year'), 2, $now));
        self::assertNull(ManagerRemovalRule::refusal(null, $old, 2, $now));
    }

    public function testSlugAndSummary(): void
    {
        self::assertSame('festival-d-ete-2027', Slug::fromName('  Festival d\'Été… 2027 !'));
        self::assertSame(Slug::FALLBACK, Slug::fromName('!!!'));
        self::assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Slug::fromName(str_repeat('Très long nom ', 20)));
        self::assertLessThanOrEqual(100, \strlen(Slug::fromName(str_repeat('Très long nom ', 20))));

        self::assertNull(Slug::summary(null));
        self::assertNull(Slug::summary('<p> </p>'));
        self::assertSame('Bonjour à tous', Slug::summary('<p>Bonjour</p><p>à <strong>tous</strong></p>'));
        self::assertSame('Au menu : crêpes, cidre Miam', Slug::summary('<p>Au menu :</p><ul><li>crêpes</li><li>cidre</li></ul><p>Miam</p>'));
        self::assertSame(200, mb_strlen((string) Slug::summary('<p>'.str_repeat('mot ', 100).'</p>')));
    }
}
