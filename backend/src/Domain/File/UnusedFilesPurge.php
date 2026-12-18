<?php

declare(strict_types=1);

namespace App\Domain\File;

use App\Entity\Enum\StoredFilePurpose;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Une image est envoyée avant l'enregistrement du formulaire qui l'utilise : si la personne
 * abandonne, elle resterait stockée et compterait dans le quota. Elle est effacée après 24 h
 * (SECURITY annexe A). Le logo d'instance est géré par `InstanceLogoUploadProcessor`.
 */
#[AsPeriodicTask(frequency: '1 day', jitter: 600)]
final readonly class UnusedFilesPurge
{
    public const string GRACE_PERIOD = 'PT24H';

    public function __construct(private Connection $connection, private StoredFiles $files, private ClockInterface $clock, private LoggerInterface $logger)
    {
    }

    /**
     * @return int nombre de fichiers effacés
     */
    public function __invoke(): int
    {
        try {
            // Une seule instruction, validée avant d'effacer le disque. Un fichier utilisé pendant ce
            // temps est protégé par sa clé étrangère : la purge échoue et reprend le lendemain.
            $names = $this->connection->fetchFirstColumn(
                'DELETE FROM stored_file f
                 WHERE f.created_at < :limit AND f.purpose <> :logo
                   AND NOT EXISTS (SELECT 1 FROM venue_map m WHERE m.image_id = f.id)
                   AND NOT EXISTS (SELECT 1 FROM event e WHERE e.cover_id = f.id)
                   AND NOT EXISTS (SELECT 1 FROM badge_type b WHERE b.logo_id = f.id)
                 RETURNING f.storage_name',
                ['limit' => $this->clock->now()->sub(new \DateInterval(self::GRACE_PERIOD)), 'logo' => StoredFilePurpose::InstanceLogo->value],
                ['limit' => Types::DATETIMETZ_IMMUTABLE],
            );
        } catch (ForeignKeyConstraintViolationException $error) {
            $this->logger->notice('Purge des fichiers inutilisés reportée : un fichier vient d\'être utilisé.', ['exception' => $error]);

            return 0;
        }

        foreach ($names as $name) {
            if (\is_string($name)) {
                $this->files->deleteContents($name);
            }
        }

        return \count($names);
    }
}
