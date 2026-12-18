<?php

declare(strict_types=1);

namespace App\Domain\File;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stockage des fichiers envoyés (SEC-10) : un dossier hors de toute racine servie ou exécutable,
 * un nom **aléatoire** sans extension, jamais dérivé du nom envoyé. Seul le service de fichiers
 * (`StoredFiles`) écrit ici.
 */
final readonly class FileStorage
{
    public function __construct(#[Autowire('%app.storage_dir%')] private string $directory)
    {
    }

    /**
     * @return string nom de stockage du fichier créé
     */
    public function write(string $bytes): string
    {
        $name = bin2hex(random_bytes(20));
        $path = $this->path($name);
        $dir = \dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0o750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Dossier de stockage inaccessible.');
        }
        if (false === file_put_contents($path, $bytes, \LOCK_EX)) {
            throw new \RuntimeException('Écriture du fichier impossible.');
        }
        @chmod($path, 0o640);

        return $name;
    }

    public function read(string $name): string
    {
        $bytes = @file_get_contents($this->path($name));
        if (false === $bytes) {
            throw new \RuntimeException('Fichier absent du stockage.');
        }

        return $bytes;
    }

    public function exists(string $name): bool
    {
        return is_file($this->path($name));
    }

    public function delete(string $name): void
    {
        @unlink($this->path($name));
    }

    /**
     * Chemin absolu d'un fichier stocké. Le nom vient toujours de la base, mais il est tout de
     * même vérifié : aucun séparateur de chemin n'atteint le système de fichiers.
     */
    public function path(string $name): string
    {
        if (1 !== preg_match('/^[a-f0-9]{40}$/', $name)) {
            throw new \InvalidArgumentException('Nom de stockage invalide.');
        }

        return $this->directory.'/'.substr($name, 0, 2).'/'.$name;
    }
}
