<?php

declare(strict_types=1);

namespace App\Tests\Badge;

use App\Badge\BadgeFace;
use App\Badge\BadgeSheet;
use App\Badge\RenderingTimeout;
use App\Badge\TcLibPdfBadgeRenderer;
use App\Domain\Badge\SheetLayout;
use App\Entity\Enum\BadgeFormat;
use App\Entity\Enum\BadgeKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Critères de BADGE-05, vérifiés sur le fichier produit.
 */
final class BadgeRendererTest extends TestCase
{
    /** 60 caractères. */
    private const string LONG_NAME = 'Marie-Antoinette Élisabeth de La Rochefoucauld-Montmorency X';

    #[DataProvider('sheets')]
    public function testSheet(BadgeFormat $format, BadgeKind $kind, bool $logo): void
    {
        $layout = SheetLayout::for($format);
        $names = ['Zoé Ÿann-Noëlle Œuvrard', self::LONG_NAME, 'Léa Roy', 'Наталья Ковальчук', 'Gjpqy'];
        while (\count($names) < 2 * $layout->perPage() + 1) {
            $names[] = 'Personne n°'.\count($names);
        }
        $pdf = $this->render($format, $kind, array_map(static fn (string $name): BadgeFace => new BadgeFace($name, 'Équipe'), $names), $logo ? self::png() : null);

        self::assertSame(['pages' => 3, 'a4' => true], PdfInspector::info($pdf));
        self::assertEqualsCanonicalizing(['IBMPlexSans yes yes yes', 'IBMPlexSans-SmBld yes yes yes'], PdfInspector::fonts($pdf));
        // Une planche porte ses badges de gauche à droite : on relit chaque badge par ses mots.
        $byBadge = array_fill(0, \count($names), []);
        foreach (PdfInspector::words($pdf) as $word) {
            $inside = null;
            for ($place = 0; $place < $layout->perPage(); ++$place) {
                $box = $layout->badge($place);
                if ($word['x1'] >= $box->x && $word['x2'] <= $box->right() && $word['y1'] >= $box->y && $word['y2'] <= $box->bottom()) {
                    $inside = $word['page'] * $layout->perPage() + $place;
                }
            }
            self::assertNotNull($inside, 'Hors de tout badge : '.json_encode($word, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
            $byBadge[$inside][] = $word['word'];
        }
        foreach ($names as $index => $name) {
            $text = implode(' ', $byBadge[$index] ?? []);
            foreach (explode(' ', $name) as $part) {
                self::assertStringContainsString($part, $text);
            }
            self::assertStringContainsString('Équipe', $text);
            self::assertStringContainsString('SÉCURITÉ', $text);
        }
        // Le nom d'un seul tenant : une planche d'un badge, lue dans l'ordre.
        foreach (['Zoé Ÿann-Noëlle Œuvrard', self::LONG_NAME] as $name) {
            self::assertStringContainsString($name, PdfInspector::text($this->render($format, $kind, [new BadgeFace($name)])));
        }
    }

    /**
     * @return iterable<string, array{BadgeFormat, BadgeKind, bool}>
     */
    public static function sheets(): iterable
    {
        foreach (BadgeFormat::cases() as $format) {
            foreach (BadgeKind::cases() as $kind) {
                yield $format->value.' '.$kind->value => [$format, $kind, BadgeKind::Volunteer !== $kind];
            }
        }
    }

    /**
     * SEC-16 : le contenu saisi est du texte, jamais du balisage, un alias ni une adresse à charger.
     */
    public function testHostileContentIsPrintedLiterallyAndLoadsNothing(): void
    {
        $canary = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($canary);
        $url = 'http://'.stream_socket_get_name($canary, false);
        $faces = [
            new BadgeFace('<img src='.$url.'>', '<script>alert(1)</script>'),
            new BadgeFace('~#PN / ~#PT', '@import url('.$url.')'),
            new BadgeFace('(a) Tj ET Q \\', '&amp; <b>gras</b>'),
        ];
        $pdf = $this->render(BadgeFormat::A6, BadgeKind::Custom, $faces);

        // Rien n'a frappé à la porte.
        self::assertFalse(@stream_socket_accept($canary, 0));
        $text = PdfInspector::text($pdf);
        foreach (['<img', '<script>alert(1)</script>', '~#PN / ~#PT', '@import url('.$url.')', '(a) Tj ET Q \\', '&amp; <b>gras</b>'] as $literal) {
            self::assertStringContainsString($literal, $text);
        }
        self::assertStringNotContainsString('/URI', $pdf);
        self::assertStringNotContainsString('/JavaScript', $pdf);
    }

    /**
     * Un caractère absent de la police ne disparaît pas en silence et ne fait rien échouer.
     */
    public function testUnsupportedCharacters(): void
    {
        $text = PdfInspector::text($this->render(BadgeFormat::Card86x54, BadgeKind::Volunteer, [
            new BadgeFace('李小龙', '12ᵉ édition'),
            new BadgeFace("Zoé\u{200D} 🎲", "aaa\u{202E}bbb"),
        ]));

        self::assertStringContainsString('Li Xiao Long', $text);
        self::assertStringContainsString('12e édition', $text);
        self::assertStringContainsString('Zoé', $text);
        self::assertStringContainsString('aaa bbb', $text);
    }

    public function testBlankBadges(): void
    {
        $pdf = $this->render(BadgeFormat::Card86x54, BadgeKind::Volunteer, array_fill(0, 11, new BadgeFace()));

        self::assertSame(['pages' => 2, 'a4' => true], PdfInspector::info($pdf));
        self::assertSame(11, substr_count(PdfInspector::text($pdf), 'SÉCURITÉ'));
    }

    public function testUnreadableLogoIsLeftOut(): void
    {
        self::assertSame(1, PdfInspector::info($this->render(BadgeFormat::A6, BadgeKind::Custom, [new BadgeFace('Zoé')], 'pas une image'))['pages']);
    }

    public function testTimeout(): void
    {
        $this->expectException(RenderingTimeout::class);
        new TcLibPdfBadgeRenderer(\dirname(__DIR__, 2).'/resources/fonts', 0)->render($this->sheet(BadgeFormat::A6, BadgeKind::Custom, [new BadgeFace('Zoé')], null));
    }

    /**
     * Le maximum autorisé reste loin des 60 s et de la mémoire d'un processus PHP.
     */
    public function testLargestGeneration(): void
    {
        $faces = array_map(static fn (int $i): BadgeFace => new BadgeFace(self::LONG_NAME.' '.$i, 'Montage et démontage de la grande salle '.$i), range(1, 500));
        $start = hrtime(true);
        $pdf = $this->render(BadgeFormat::A6, BadgeKind::Custom, $faces, self::png());

        self::assertSame(['pages' => 250, 'a4' => true], PdfInspector::info($pdf));
        self::assertLessThan(20.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * @param list<BadgeFace> $faces
     */
    private function render(BadgeFormat $format, BadgeKind $kind, array $faces, ?string $logo = null): string
    {
        return new TcLibPdfBadgeRenderer(\dirname(__DIR__, 2).'/resources/fonts')->render($this->sheet($format, $kind, $faces, $logo));
    }

    /**
     * @param list<BadgeFace> $faces
     */
    private function sheet(BadgeFormat $format, BadgeKind $kind, array $faces, ?string $logo): BadgeSheet
    {
        return new BadgeSheet($format, $kind, 'Festival des mondes imaginaires', 'SÉCURITÉ', '#da1e28', $logo, $faces);
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(1200, 700);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
