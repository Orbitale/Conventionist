<?php

declare(strict_types=1);

namespace App\Domain\Badge;

/**
 * Mesure d'une chaîne dans la police des badges.
 */
interface TextMeasure
{
    /**
     * Largeur en millimètres au corps donné (points).
     */
    public function width(string $text, float $sizePt, bool $bold = true): float;
}
