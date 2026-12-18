<?php

declare(strict_types=1);

namespace App\Badge;

use App\Entity\Enum\BadgeFormat;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Cotes du modèle de badge par format, en millimètres et en points.
 */
#[Exclude]
final readonly class BadgeTemplate
{
    private function __construct(
        public float $padding,
        public float $bandHeight,
        /** Filet de couleur sous le nom de l'évènement (animateur, listes libres). */
        public float $ruleHeight,
        public float $labelMaxPt,
        public float $labelMinPt,
        public float $eventMaxPt,
        public float $eventMinPt,
        public float $logoWidth,
        public float $logoHeight,
        /** Logo au-dessus du nom de l'évènement (A6), sinon à sa gauche. */
        public bool $logoAbove,
        public float $eventHeight,
        public float $secondaryHeight,
    ) {
    }

    public static function for(BadgeFormat $format): self
    {
        return match ($format) {
            BadgeFormat::Card86x54 => new self(4.0, 12.0, 0.7, 18.0, 8.0, 11.0, 9.0, 24.0, 10.0, false, 11.0, 8.0),
            BadgeFormat::A6 => new self(6.0, 26.0, 1.2, 30.0, 9.0, 16.0, 11.0, 60.0, 28.0, true, 12.0, 14.0),
        };
    }
}
