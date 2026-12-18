<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use App\Entity\Enum\BadgeFormat;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Planche A4 portrait (BADGE-05) : place des badges et traits de coupe, en millimètres.
 *
 *  - 86 × 54 mm : 2 × 5, bord à bord, centrés ;
 *  - A6 : 2 × 1, réduit de 105 × 148 à 100 × 140,95 mm (mêmes proportions) pour laisser 5 mm de
 *    chaque côté aux traits de coupe ; placé en haut, la moitié basse de la feuille reste utilisable.
 *
 * Les badges sont bord à bord : une seule coupe sépare deux voisins, et tous les traits sont dans
 * les marges, hors de toute zone de badge. Une planche incomplète ne porte que les traits utiles.
 */
#[Exclude]
final readonly class SheetLayout
{
    public const float PAGE_WIDTH = 210.0;
    public const float PAGE_HEIGHT = 297.0;
    public const float MARK_WIDTH = 0.2;
    public const float MARK_LENGTH = 4.0;
    /** Écart entre le bord des badges et le trait : la coupe ne laisse pas de trace. */
    public const float MARK_GAP = 0.6;

    /**
     * @param int<1, max> $columns
     * @param int<1, max> $rows
     */
    private function __construct(
        public int $columns,
        public int $rows,
        public float $badgeWidth,
        public float $badgeHeight,
        public float $left,
        public float $top,
    ) {
    }

    public static function for(BadgeFormat $format): self
    {
        return match ($format) {
            BadgeFormat::Card86x54 => new self(2, 5, 86.0, 54.0, 19.0, 13.5),
            BadgeFormat::A6 => new self(2, 1, 100.0, 148.0 * 100.0 / 105.0, 5.0, 10.0),
        };
    }

    /**
     * @return int<1, max>
     */
    public function perPage(): int
    {
        return $this->columns * $this->rows;
    }

    public function pageCount(int $badges): int
    {
        return intdiv($badges + $this->perPage() - 1, $this->perPage());
    }

    /**
     * Place du badge de rang `$index` sur sa page (de gauche à droite, puis de haut en bas).
     */
    public function badge(int $index): Box
    {
        return new Box(
            $this->left + ($index % $this->columns) * $this->badgeWidth,
            $this->top + intdiv($index, $this->columns) * $this->badgeHeight,
            $this->badgeWidth,
            $this->badgeHeight,
        );
    }

    /**
     * Traits de coupe d'une page portant `$badges` badges.
     *
     * @return list<array{float, float, float, float}> x1, y1, x2, y2
     */
    public function cropMarks(int $badges): array
    {
        if ($badges < 1) {
            return [];
        }
        $columns = min($badges, $this->columns);
        $rows = intdiv($badges + $this->columns - 1, $this->columns);
        $right = $this->left + $columns * $this->badgeWidth;
        $bottom = $this->top + $rows * $this->badgeHeight;
        $near = self::MARK_GAP;
        $far = self::MARK_GAP + self::MARK_LENGTH;

        $marks = [];
        for ($column = 0; $column <= $columns; ++$column) {
            $x = $this->left + $column * $this->badgeWidth;
            $marks[] = [$x, $this->top - $far, $x, $this->top - $near];
            $marks[] = [$x, $bottom + $near, $x, $bottom + $far];
        }
        for ($row = 0; $row <= $rows; ++$row) {
            $y = $this->top + $row * $this->badgeHeight;
            $marks[] = [$this->left - $far, $y, $this->left - $near, $y];
            $marks[] = [$right + $near, $y, $right + $far, $y];
        }

        return $marks;
    }
}
