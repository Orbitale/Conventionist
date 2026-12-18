<?php

declare(strict_types=1);

namespace App\Tests\Badge\Unit;

use App\Domain\Badge\TextFitter;
use App\Domain\Badge\TextMeasure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ajustement des noms (BADGE-04), avec une police fictive : chaque caractère vaut un dixième de
 * millimètre par point de corps (à 28 pt : 2,8 mm ; à 14 pt : 1,4 mm).
 */
final class TextFitterTest extends TestCase
{
    private TextFitter $fitter;

    protected function setUp(): void
    {
        $this->fitter = new TextFitter(new class implements TextMeasure {
            public function width(string $text, float $sizePt, bool $bold = true): float
            {
                return round(mb_strlen($text) * $sizePt / 10, 6);
            }
        });
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('names')]
    public function testName(string $name, float $size, array $lines, bool $truncated = false): void
    {
        // 28 mm : 10 caractères à 28 pt, 20 à 14 pt.
        $fitted = $this->fitter->name($name, 28.0);

        self::assertSame($size, $fitted->sizePt);
        self::assertSame($lines, $fitted->lines);
        self::assertSame($truncated, $fitted->truncated);
    }

    /**
     * @return iterable<string, array{0: string, 1: float, 2: list<string>, 3?: bool}>
     */
    public static function names(): iterable
    {
        yield 'corps de départ' => ['Zoé Élodie', 28.0, ['Zoé Élodie']];
        yield 'réduit d\'un point' => [str_repeat('a', 11), 25.0, [str_repeat('a', 11)]];
        yield 'corps minimal, une ligne' => [str_repeat('é', 20), 14.0, [str_repeat('é', 20)]];
        yield 'deux lignes équilibrées' => ['Marie Antoinette de La Tour', 14.0, ['Marie Antoinette', 'de La Tour']];
        yield 'coupure après un trait d\'union' => ['Vandenbroucke-Delacroix', 14.0, ['Vandenbroucke-', 'Delacroix']];
        yield 'mot trop long : coupé au caractère' => [str_repeat('a', 30), 14.0, [str_repeat('a', 20), str_repeat('a', 10)]];
        yield 'trop long pour deux lignes' => ['Marie Antoinette de La Tour du Pin de Montmorency', 14.0, ['Marie Antoinette de', 'La Tour du Pin de M…'], true];
        yield 'mot démesuré' => [str_repeat('a', 60), 14.0, [str_repeat('a', 20), str_repeat('a', 19).'…'], true];
    }

    public function testLineIsReducedThenTruncated(): void
    {
        self::assertSame(9.0, $this->fitter->line(str_repeat('a', 31), 28.0, 11.0, 8.0)->sizePt);
        $fitted = $this->fitter->line(str_repeat('a', 40), 28.0, 11.0, 8.0);
        self::assertSame([str_repeat('a', 34).'…'], $fitted->lines);
        self::assertTrue($fitted->truncated);
    }
}
