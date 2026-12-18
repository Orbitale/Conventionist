<?php

declare(strict_types=1);

namespace App\Domain\Badge;

/**
 * Ajustement des textes d'un badge (BADGE-04).
 *
 *  - nom : 28 pt, réduit par pas de 1 pt jusqu'à 14 pt pour tenir sur une ligne ; sinon 2 lignes à
 *    14 pt ; sinon la seconde ligne est tronquée avec « … » ;
 *  - libellé et ligne secondaire : une ligne, réduits jusqu'à un corps minimal, puis tronqués ;
 *  - nom de l'évènement : comme le nom, dans des corps plus petits.
 *
 * La coupure en deux lignes préfère une espace ; à défaut après un trait d'union, une apostrophe ou
 * une barre ; et seulement si rien d'autre ne convient, au milieu d'un mot.
 */
final readonly class TextFitter
{
    public const float NAME_MAX = 28.0;
    public const float NAME_MIN = 14.0;
    private const string ELLIPSIS = '…';

    public function __construct(private TextMeasure $measure)
    {
    }

    public function name(string $name, float $width): FittedText
    {
        return $this->block($name, $width, self::NAME_MAX, self::NAME_MIN, true);
    }

    /**
     * Une ligne, réduite de `$maxPt` à `$minPt` ; sinon deux lignes au corps minimal.
     */
    public function block(string $text, float $width, float $maxPt, float $minPt, bool $bold): FittedText
    {
        for ($size = $maxPt; $size >= $minPt; --$size) {
            if ($this->fits($text, $size, $width, $bold)) {
                return new FittedText([$text], $size);
            }
        }

        return $this->twoLines($text, $width, $minPt, $bold);
    }

    public function line(string $text, float $width, float $maxPt, float $minPt, bool $bold = false): FittedText
    {
        for ($size = $maxPt; $size >= $minPt; --$size) {
            if ($this->fits($text, $size, $width, $bold)) {
                return new FittedText([$text], $size);
            }
        }

        return new FittedText([$this->truncate($text, $minPt, $width, $bold)], $minPt, true);
    }

    private function twoLines(string $name, float $width, float $size, bool $bold): FittedText
    {
        foreach (['/\s+/u', '/(?<=[-‐\'’\/])(?=\S)/u'] as $separator) {
            $best = null;
            $bestWidth = \INF;
            foreach ($this->splits($name, $separator) as [$first, $second]) {
                $widest = max($this->measure->width($first, $size, $bold), $this->measure->width($second, $size, $bold));
                if ($widest <= $width && $widest < $bestWidth) {
                    $best = [$first, $second];
                    $bestWidth = $widest;
                }
            }
            if (null !== $best) {
                return new FittedText($best, $size);
            }
        }

        // Aucune coupure propre ne suffit : la première ligne est remplie, la seconde coupée.
        [$first, $second] = $this->fill($name, $size, $width, $bold);
        if ($this->fits($second, $size, $width, $bold)) {
            return new FittedText([$first, $second], $size);
        }

        return new FittedText([$first, $this->truncate($second, $size, $width, $bold)], $size, true);
    }

    /**
     * @return iterable<array{string, string}>
     */
    private function splits(string $text, string $separator): iterable
    {
        $parts = preg_split($separator, $text, -1, \PREG_SPLIT_OFFSET_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (\array_slice($parts, 1) as [, $offset]) {
            yield [rtrim(substr($text, 0, $offset)), substr($text, $offset)];
        }
    }

    /**
     * Première ligne la plus longue possible, coupée à une espace si elle en garde au moins la
     * moitié, sinon au caractère.
     *
     * @return array{string, string}
     */
    private function fill(string $text, float $size, float $width, bool $bold): array
    {
        $longest = null;
        foreach ($this->splits($text, '/\s+/u') as [$first, $second]) {
            if ($this->fits($first, $size, $width, $bold)) {
                $longest = [$first, $second];
            }
        }
        if (null !== $longest && $this->measure->width($longest[0], $size, $bold) >= $width / 2) {
            return $longest;
        }

        $count = $this->longestPrefix($text, $size, $width, $bold);

        return [rtrim(mb_substr($text, 0, $count)), ltrim(mb_substr($text, $count))];
    }

    private function truncate(string $text, float $size, float $width, bool $bold): string
    {
        $count = $this->longestPrefix($text, $size, $width - $this->measure->width(self::ELLIPSIS, $size, $bold), $bold);

        return rtrim(mb_substr($text, 0, $count)).self::ELLIPSIS;
    }

    private function longestPrefix(string $text, float $size, float $width, bool $bold): int
    {
        $low = 0;
        $high = mb_strlen($text);
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->fits(mb_substr($text, 0, $middle), $size, $width, $bold)) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return max(1, $low);
    }

    private function fits(string $text, float $size, float $width, bool $bold): bool
    {
        return $this->measure->width($text, $size, $bold) <= $width;
    }
}
