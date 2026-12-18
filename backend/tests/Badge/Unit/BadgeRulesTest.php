<?php

declare(strict_types=1);

namespace App\Tests\Badge\Unit;

use App\Domain\Badge\BadgeColors;
use App\Domain\Badge\BadgePerson;
use App\Domain\Badge\BadgeText;
use App\Domain\Badge\DuplicateRule;
use App\Domain\Badge\MainDutyRule;
use App\Domain\Badge\RosterEntry;
use App\Domain\Badge\RosterRule;
use App\Domain\Badge\SheetLayout;
use App\Entity\Enum\BadgeFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class BadgeRulesTest extends TestCase
{
    public function testBandTextAlwaysReaches45(): void
    {
        for ($r = 0; $r <= 255; $r += 15) {
            for ($g = 0; $g <= 255; $g += 15) {
                for ($b = 0; $b <= 255; $b += 15) {
                    $color = \sprintf('#%02x%02x%02x', $r, $g, $b);
                    self::assertGreaterThanOrEqual(4.5, BadgeColors::contrast(BadgeColors::textOn($color), $color), $color);
                }
            }
        }
        self::assertSame('#ffffff', BadgeColors::textOn('#0f62fe'));
        self::assertSame('#000000', BadgeColors::textOn('#F1C21B'));
        self::assertEqualsWithDelta(21.0, BadgeColors::contrast('#000000', '#ffffff'), 0.001);
    }

    #[DataProvider('formats')]
    public function testLayout(BadgeFormat $format, int $perPage, float $width, float $ratio): void
    {
        $layout = SheetLayout::for($format);
        self::assertSame($perPage, $layout->perPage());
        self::assertSame([0, 1, 1, 2], [$layout->pageCount(0), $layout->pageCount(1), $layout->pageCount($perPage), $layout->pageCount($perPage + 1)]);
        self::assertEqualsWithDelta($width, $layout->badgeWidth, 0.001);
        self::assertEqualsWithDelta($ratio, $layout->badgeWidth / $layout->badgeHeight, 0.001);

        for ($badges = 1; $badges <= $perPage; ++$badges) {
            $boxes = array_map($layout->badge(...), range(0, $badges - 1));
            foreach ($boxes as $box) {
                self::assertGreaterThanOrEqual(5.0, $box->x);
                self::assertLessThanOrEqual(205.0, $box->right());
                self::assertGreaterThanOrEqual(5.0, $box->y);
                self::assertLessThanOrEqual(292.0, $box->bottom());
            }
            foreach ($layout->cropMarks($badges) as [$x1, $y1, $x2, $y2]) {
                self::assertGreaterThanOrEqual(0.0, min($x1, $y1));
                self::assertLessThanOrEqual(210.0, max($x1, $x2));
                self::assertLessThanOrEqual(297.0, max($y1, $y2));
                foreach ($boxes as $box) {
                    // Aucun trait dans la zone d'un badge, épaisseur comprise.
                    $outside = max($x1, $x2) + 0.1 <= $box->x || min($x1, $x2) - 0.1 >= $box->right() || max($y1, $y2) + 0.1 <= $box->y || min($y1, $y2) - 0.1 >= $box->bottom();
                    self::assertTrue($outside, \sprintf('Trait (%s %s %s %s)', $x1, $y1, $x2, $y2));
                }
            }
        }
        self::assertSame([], $layout->cropMarks(0));
    }

    /**
     * @return iterable<string, array{BadgeFormat, int, float, float}>
     */
    public static function formats(): iterable
    {
        yield '86 × 54' => [BadgeFormat::Card86x54, 10, 86.0, 86 / 54];
        yield 'A6' => [BadgeFormat::A6, 2, 100.0, 105 / 148];
    }

    public function testReconcile(): void
    {
        [$kept, $new, $back] = [Uuid::v7(), Uuid::v7(), Uuid::v7()];
        $people = [
            BadgePerson::volunteer($kept, 'Zoé', 'Accueil'),
            BadgePerson::volunteer($new, 'Sacha', null),
            BadgePerson::volunteer($back, 'Lou', 'Buvette'),
            BadgePerson::volunteer($new, 'Sacha en double', null),
        ];
        $key = static fn (Uuid $id): string => BadgePerson::key('volunteer', $id->toRfc4122());

        $change = RosterRule::reconcile($people, [
            new RosterEntry('kept', $key($kept), 'Régie', false, false),
            new RosterEntry('back', $key($back), 'Écrit à la main', true, true),
            new RosterEntry('gone', $key(Uuid::v7()), null, false, false),
            new RosterEntry('orphan', null, null, false, false),
            new RosterEntry('already', null, null, true, false),
        ]);

        self::assertSame(['Sacha'], array_map(static fn (BadgePerson $p): string => $p->name, $change->add));
        self::assertSame(['gone', 'orphan'], $change->flag);
        self::assertSame(['back'], $change->unflag);
        self::assertSame(['kept' => 'Accueil'], $change->secondaryLines, 'Une ligne retouchée n\'est pas écrasée.');
    }

    public function testMainDuty(): void
    {
        $duty = static fn (?string $team, string $post, int $from, int $to): array => ['team' => $team, 'post' => $post, 'startsAt' => new \DateTimeImmutable('@'.$from * 3600), 'endsAt' => new \DateTimeImmutable('@'.$to * 3600)];

        self::assertNull(MainDutyRule::label([]));
        self::assertSame('Caisse', MainDutyRule::label([$duty(null, 'Caisse', 1, 2)]));
        self::assertSame('Accueil', MainDutyRule::label([$duty('Régie', 'Son', 1, 4), $duty('Accueil', 'Porte', 5, 7), $duty('Accueil', 'Vestiaire', 8, 10)]));
        self::assertSame('Régie', MainDutyRule::label([$duty('Accueil', 'Porte', 5, 7), $duty('Régie', 'Son', 1, 3)]), 'À égalité : la première affectation.');
        self::assertSame('404', MainDutyRule::label([$duty('404', 'Porte', 5, 7)]));
    }

    public function testDuplicates(): void
    {
        $entry = static fn (string $id, string $name, ?string $line = null, ?string $person = null): array => ['id' => $id, 'name' => $name, 'secondaryLine' => $line, 'personKey' => $person];

        self::assertEqualsCanonicalizing(['1', '3'], DuplicateRule::redundant([
            $entry('1', 'camille  durand'),
            $entry('2', 'Camille Durand', 'Presse'),
            $entry('3', 'Camille Durand', 'PRESSE'),
            $entry('4', 'Camille Durand', 'Régie'),
            $entry('5', 'Élodie'),
            $entry('6', 'Elodie'),
            $entry('7', 'Lou', null, 'user:a'),
            $entry('8', 'Lou', null, 'user:b'),
        ]));
    }

    public function testText(): void
    {
        self::assertSame('Zoé Durand', BadgeText::line("  Zoe\u{0301}\u{00A0} Durand "));
        self::assertNull(BadgeText::optional(" \u{00A0} "));
        self::assertTrue(BadgeText::isForbidden("a\nb"));
        self::assertTrue(BadgeText::isForbidden("a\u{202E}b"));
        self::assertFalse(BadgeText::isForbidden('<b>Zoé</b>'));
        self::assertSame('a b', BadgeText::printable("a\u{202E}b\0"));
        self::assertSame('zoe oeuvrard', BadgeText::sortKey('Zoé ŒUVRARD'));
    }
}
