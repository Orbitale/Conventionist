<?php

declare(strict_types=1);

namespace App\Domain\File;

use App\Entity\Enum\EventStatus;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Event;
use App\Entity\EventMap;
use App\Entity\InstanceSettings;
use App\Entity\StoredFile;
use App\Entity\VenueMap;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Visibilité d'un fichier envoyé (SEC-10). Un fichier est **public si et seulement s'il est** :
 * le logo courant de l'instance, la couverture d'un évènement publié, ou le fond d'un plan publié
 * affiché par au moins un évènement publié de son lieu. Tout le reste est privé.
 */
final readonly class FileAccess
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function isPublic(StoredFile $file): bool
    {
        return match ($file->purpose) {
            StoredFilePurpose::InstanceLogo => $this->count(
                \sprintf('SELECT COUNT(s) FROM %s s WHERE s.logoFileId = :id', InstanceSettings::class),
                ['id' => $file->id],
            ),
            StoredFilePurpose::EventCover => $this->count(
                \sprintf('SELECT COUNT(e.id) FROM %s e WHERE e.cover = :file AND e.status = :published', Event::class),
                ['file' => $file, 'published' => EventStatus::Published],
            ),
            StoredFilePurpose::MapBackground => $this->count(
                \sprintf('SELECT COUNT(em.id) FROM %s em JOIN em.map m JOIN em.event e WHERE m.image = :file AND m.published = true AND m.venue = e.venue AND e.status = :published', EventMap::class),
                ['file' => $file, 'published' => EventStatus::Published],
            ),
            StoredFilePurpose::BadgeLogo => false,
        };
    }

    /**
     * @return list<VenueMap> plans dont ce fichier est le fond
     */
    public function mapsUsing(StoredFile $file): array
    {
        /** @var list<VenueMap> $maps */
        $maps = $this->em->createQueryBuilder()->select('m')->from(VenueMap::class, 'm')->where('m.image = :file')->setParameter('file', $file)->getQuery()->getResult();

        return $maps;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function count(string $dql, array $parameters): bool
    {
        $query = $this->em->createQuery($dql);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value, 'id' === $name ? 'uuid' : null);
        }

        return (int) $query->getSingleScalarResult() > 0;
    }
}
