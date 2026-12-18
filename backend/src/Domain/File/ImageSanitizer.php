<?php

declare(strict_types=1);

namespace App\Domain\File;

/**
 * Validation et réencodage des images envoyées (SEC-10, SECURITY annexe A). Règle pure : aucun
 * accès à la base ni au stockage.
 *
 *  1. poids ≤ limite, vérifié **avant** toute lecture du contenu ;
 *  2. type réel lu dans le contenu (signature), jamais dans le nom ni le type annoncé :
 *     JPEG, PNG ou WebP seulement (pas de SVG, pas de GIF) ;
 *  3. dimensions lues dans l'en-tête, ≤ 6000 × 6000 px, refusées **avant décodage** ;
 *  4. décodage puis **réencodage** dans le même format, réduit à 4000 px de grand côté : les
 *     métadonnées (EXIF, GPS, profils, commentaires) et toute charge ajoutée après les données
 *     d'image disparaissent ; l'orientation EXIF d'un JPEG est appliquée avant d'être perdue.
 */
final class ImageSanitizer
{
    /** 8 Mo. */
    public const int MAX_BYTES = 8 * 1024 * 1024;
    /** Limite en mode démonstration : 2 Mo. */
    public const int MAX_BYTES_DEMO = 2 * 1024 * 1024;
    public const int MAX_INPUT_SIDE = 6000;
    public const int MAX_OUTPUT_SIDE = 4000;

    private const array MIME_TYPES = [
        \IMAGETYPE_JPEG => 'image/jpeg',
        \IMAGETYPE_PNG => 'image/png',
        \IMAGETYPE_WEBP => 'image/webp',
    ];

    public const array EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * @throws ImageRejected
     */
    public function sanitize(string $path, int $maxBytes = self::MAX_BYTES): SanitizedImage
    {
        $size = @filesize($path);
        if (false === $size || 0 === $size) {
            throw new ImageRejected(ImageRejected::MISSING);
        }
        if ($size > $maxBytes) {
            throw new ImageRejected(ImageRejected::TOO_LARGE);
        }

        $type = self::detectType($path);
        if (null === $type) {
            throw new ImageRejected(ImageRejected::UNSUPPORTED_TYPE);
        }

        // En-tête seulement : aucune allocation proportionnelle à l'image.
        $info = @getimagesize($path);
        if (false === $info || $info[2] !== $type || $info[0] < 1 || $info[1] < 1) {
            throw new ImageRejected(ImageRejected::INVALID_IMAGE);
        }
        [$width, $height] = $info;
        if ($width > self::MAX_INPUT_SIDE || $height > self::MAX_INPUT_SIDE) {
            throw new ImageRejected(ImageRejected::DIMENSIONS_TOO_LARGE);
        }

        $image = match ($type) {
            \IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            \IMAGETYPE_PNG => @imagecreatefrompng($path),
            default => @imagecreatefromwebp($path),
        };
        if (false === $image) {
            // Fichier tronqué, WebP animé, contenu qui n'est pas l'image annoncée par sa signature.
            throw new ImageRejected(ImageRejected::INVALID_IMAGE);
        }

        if (imagesx($image) !== $width || imagesy($image) !== $height) {
            // L'image décodée n'est pas celle que l'en-tête annonçait : fichier forgé.
            throw new ImageRejected(ImageRejected::INVALID_IMAGE);
        }

        $longest = max($width, $height);
        if ($longest > self::MAX_OUTPUT_SIDE) {
            $ratio = self::MAX_OUTPUT_SIDE / $longest;
            $newWidth = max(1, (int) round($width * $ratio));
            $newHeight = max(1, (int) round($height * $ratio));
            $resized = imagecreatetruecolor($newWidth, $newHeight);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
            $image = $resized;
            unset($resized);
        }

        // Après la réduction : une rotation alloue une seconde image, autant qu'elle soit petite.
        if (\IMAGETYPE_JPEG === $type) {
            $image = self::applyExifOrientation($image, $path);
        }
        $width = imagesx($image);
        $height = imagesy($image);

        if (\IMAGETYPE_JPEG !== $type) {
            imagepalettetotruecolor($image);
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        ob_start();
        $written = match ($type) {
            \IMAGETYPE_JPEG => imagejpeg($image, null, 85),
            \IMAGETYPE_PNG => imagepng($image, null, 6),
            default => imagewebp($image, null, 85),
        };
        $bytes = (string) ob_get_clean();
        if (!$written || '' === $bytes) {
            throw new ImageRejected(ImageRejected::INVALID_IMAGE);
        }

        return new SanitizedImage($bytes, self::MIME_TYPES[$type], $width, $height);
    }

    /**
     * Type réel d'après la signature du contenu ; nul si ce n'est ni JPEG, ni PNG, ni WebP.
     */
    private static function detectType(string $path): ?int
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return null;
        }
        $head = (string) fread($handle, 12);
        fclose($handle);

        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => \IMAGETYPE_JPEG,
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => \IMAGETYPE_PNG,
            12 === \strlen($head) && str_starts_with($head, 'RIFF') && 'WEBP' === substr($head, 8, 4) => \IMAGETYPE_WEBP,
            default => null,
        };
    }

    private static function applyExifOrientation(\GdImage $image, string $path): \GdImage
    {
        if (!\function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($path);
        $orientation = \is_array($exif) && \is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;
        if (\in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, \in_array($orientation, [2, 5, 7], true) ? \IMG_FLIP_HORIZONTAL : \IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        if (0 === $angle) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return false === $rotated ? $image : $rotated;
    }
}
