<?php

declare(strict_types=1);

namespace App\Badge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Logo prêt à être posé dans le PDF : décodé, réduit à la définition utile à l'impression, aplati
 * sur du blanc et réencodé en PNG. La bibliothèque PDF ne reçoit jamais le fichier d'origine.
 */
#[Exclude]
final readonly class LogoImage
{
    /** 60 mm à 300 points par pouce. */
    private const int MAX_SIDE = 720;

    private function __construct(public string $png, public int $width, public int $height)
    {
    }

    /**
     * Nul si l'image est illisible : un badge sans logo vaut mieux que pas de badge.
     */
    public static function prepare(string $bytes): ?self
    {
        $source = @imagecreatefromstring($bytes);
        if (false === $source) {
            return null;
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $ratio = min(1.0, self::MAX_SIDE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $ratio));
        $targetHeight = max(1, (int) round($height * $ratio));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagepng($target, null, 6);

        return new self((string) ob_get_clean(), $targetWidth, $targetHeight);
    }
}
