<?php

declare(strict_types=1);

namespace App\Domain\Badge;

/**
 * Couleur du texte posé sur le bandeau : noir ou blanc, celui qui contraste le plus (BADGE-04 ;
 * WCAG 2.x). Le meilleur des deux vaut toujours au moins 4,5:1, quelle que soit la couleur.
 */
final class BadgeColors
{
    public const string BLACK = '#000000';
    public const string WHITE = '#ffffff';

    public static function textOn(string $background): string
    {
        return self::contrast(self::WHITE, $background) >= self::contrast(self::BLACK, $background) ? self::WHITE : self::BLACK;
    }

    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function luminance(string $color): float
    {
        if (1 !== preg_match('/^#[0-9a-f]{6}$/i', $color)) {
            throw new \InvalidArgumentException(\sprintf('Couleur invalide : « %s ».', $color));
        }
        $linear = array_map(static function (string $hex): float {
            $channel = hexdec($hex) / 255;

            return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }
}
