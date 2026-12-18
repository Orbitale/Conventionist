<?php

declare(strict_types=1);

namespace App\Tests\Security\Tooling;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Fichiers d'envoi fabriqués pour les tests (`multipart/form-data`), décrits par une courte chaîne :
 *
 *     png:16x16        image PNG valide de 16 × 16 px (aussi `jpeg:`, `webp:`)
 *     text:bonjour     fichier dont le contenu est ce texte (ni image, ni type admis)
 *     bytes:<base64>   contenu binaire arbitraire
 *
 * Utilisé par la matrice (`request.files: { file: 'png:16x16' }`) et par `ApiTester::upload()`.
 */
final class UploadFixtures
{
    /** @var list<string> */
    private static array $created = [];

    public static function file(string $spec, ?string $clientName = null): UploadedFile
    {
        [$kind, $argument] = array_pad(explode(':', $spec, 2), 2, '');
        $bytes = match ($kind) {
            'png', 'jpeg', 'webp' => self::image($kind, $argument),
            'text' => $argument,
            'bytes' => (string) base64_decode($argument, true),
            default => throw new \InvalidArgumentException(\sprintf('Fichier d\'envoi inconnu : « %s » (png:LxH, jpeg:LxH, webp:LxH, text:…, bytes:…).', $spec)),
        };

        return self::fromBytes($bytes, $clientName ?? ('text' === $kind || 'bytes' === $kind ? 'fichier.bin' : 'image.'.$kind));
    }

    public static function fromBytes(string $bytes, string $clientName = 'image.png'): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'conventionist-upload-');
        file_put_contents($path, $bytes);
        self::$created[] = $path;

        return new UploadedFile($path, $clientName, null, null, true);
    }

    /**
     * Contenu d'une image unie aux dimensions données (`16x16`).
     */
    public static function image(string $format, string $dimensions = '16x16'): string
    {
        if (1 !== preg_match('/^(\d{1,5})x(\d{1,5})$/', $dimensions, $m)) {
            throw new \InvalidArgumentException(\sprintf('Dimensions attendues « LxH », reçu « %s ».', $dimensions));
        }
        $image = imagecreatetruecolor(max(1, (int) $m[1]), max(1, (int) $m[2]));
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 30, 120, 180));
        ob_start();
        match ($format) {
            'png' => imagepng($image),
            'jpeg' => imagejpeg($image, null, 90),
            'webp' => imagewebp($image, null, 90),
            default => throw new \InvalidArgumentException(\sprintf('Format d\'image inconnu : %s', $format)),
        };

        return (string) ob_get_clean();
    }

    /**
     * Supprime les fichiers temporaires créés (à appeler en fin de test).
     */
    public static function cleanUp(): void
    {
        foreach (self::$created as $path) {
            @unlink($path);
        }
        self::$created = [];
    }
}
