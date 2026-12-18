<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Domain\File\FileStorage;

/**
 * Écrit une image dessinée par une fixture sous un nom **déterministe** : recharger les données
 * d'exemple n'accumule pas de fichiers. L'écriture est atomique et n'a lieu que si le contenu change :
 * une image en cours de lecture n'est jamais tronquée pendant une réinitialisation.
 */
final class FixtureImage
{
    /**
     * @param string $key clé stable de l'image, propre à la fixture
     *
     * @return array{string, int} nom de stockage et poids en octets
     */
    public static function store(FileStorage $storage, string $key, \GdImage $image): array
    {
        ob_start();
        imagepng($image, null, 6);
        $bytes = (string) ob_get_clean();

        $name = sha1($key);
        $path = $storage->path($name);
        if (!is_dir(\dirname($path)) && !@mkdir(\dirname($path), 0o750, true) && !is_dir(\dirname($path))) {
            throw new \RuntimeException('Dossier de stockage inaccessible.');
        }
        if (!is_file($path) || file_get_contents($path) !== $bytes) {
            $temporary = $path.'.'.bin2hex(random_bytes(4));
            if (false === file_put_contents($temporary, $bytes) || !rename($temporary, $path)) {
                throw new \RuntimeException('Écriture du fichier impossible.');
            }
        }

        return [$name, \strlen($bytes)];
    }

    /**
     * Fond de plan : les murs des emplacements, à l'échelle de l'image.
     *
     * @param array<string, array{float, float, float, float}> $shapes rectangles relatifs [x1, y1, x2, y2]
     */
    public static function floorPlan(array $shapes, int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 250, 249, 245));
        $wall = (int) imagecolorallocate($image, 60, 66, 82);
        $fill = (int) imagecolorallocate($image, 226, 232, 240);
        imagesetthickness($image, 4);
        imagerectangle($image, 12, 12, $width - 13, $height - 13, $wall);
        foreach ($shapes as [$x1, $y1, $x2, $y2]) {
            $box = [(int) round($x1 * $width), (int) round($y1 * $height), (int) round($x2 * $width), (int) round($y2 * $height)];
            imagefilledrectangle($image, $box[0], $box[1], $box[2], $box[3], $fill);
            imagerectangle($image, $box[0], $box[1], $box[2], $box[3], $wall);
        }

        return $image;
    }
}
