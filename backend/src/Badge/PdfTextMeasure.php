<?php

declare(strict_types=1);

namespace App\Badge;

use App\Domain\Badge\TextMeasure;
use Com\Tecnick\Pdf\Tcpdf;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Mesure dans les polices embarquées. Les chasses sont proportionnelles au corps : chaque
 * caractère n'est mesuré qu'une fois, au corps de référence, dans un document à part.
 */
#[Exclude]
final class PdfTextMeasure implements TextMeasure
{
    public const float REFERENCE_PT = 100.0;
    private const float MM_PER_POINT = 25.4 / 72;

    /** @var array<string, float> */
    private array $widths = [];
    /** @var array<string, bool> */
    private array $known = [];

    public function __construct(private readonly Tcpdf $regular, private readonly Tcpdf $bold)
    {
    }

    /**
     * Vrai si les deux polices savent dessiner ce caractère.
     */
    public function has(string $character): bool
    {
        return $this->known[$character] ??= $this->regular->font->isCharDefined(mb_ord($character)) && $this->bold->font->isCharDefined(mb_ord($character));
    }

    public function width(string $text, float $sizePt, bool $bold = true): float
    {
        $total = 0.0;
        foreach (mb_str_split($text) as $character) {
            $total += $this->widths[($bold ? 'b' : 'r').$character] ??= ($bold ? $this->bold : $this->regular)->font->getCharWidth(mb_ord($character));
        }

        return $total * $sizePt / self::REFERENCE_PT * self::MM_PER_POINT;
    }
}
