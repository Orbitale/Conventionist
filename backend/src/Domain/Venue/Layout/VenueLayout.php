<?php

declare(strict_types=1);

namespace App\Domain\Venue\Layout;

use App\Domain\Venue\Tree\LocationTree;
use App\Entity\Location;
use App\Entity\LocationEquipment;
use App\Entity\Venue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lecture de l'agencement d'un lieu (LIEU-04, LIEU-05).
 */
final readonly class VenueLayout
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function tree(Venue $venue): LocationTree
    {
        /** @var list<Location> $locations */
        $locations = $this->em->createQueryBuilder()->select('l')->from(Location::class, 'l')
            ->where('l.venue = :venue')->setParameter('venue', $venue)->getQuery()->getResult();

        return new LocationTree($locations);
    }

    /**
     * @param list<Location> $locations
     *
     * @return array<string, list<LocationEquipment>> matériel par identifiant d'emplacement, trié par nom
     */
    public function equipmentOf(array $locations): array
    {
        if ([] === $locations) {
            return [];
        }
        /** @var list<LocationEquipment> $rows */
        $rows = $this->em->createQueryBuilder()->select('e')->from(LocationEquipment::class, 'e')
            ->where('e.location IN (:locations)')->setParameter('locations', $locations)
            ->orderBy('e.name', 'ASC')->addOrderBy('e.id', 'ASC')->getQuery()->getResult();
        $byLocation = [];
        foreach ($rows as $row) {
            $byLocation[$row->location->id->toRfc4122()][] = $row;
        }

        return $byLocation;
    }

    /**
     * Emplacement du lieu désigné par un identifiant reçu du client (SEC-07), ou nul.
     */
    public function locationOf(Venue $venue, ?\Symfony\Component\Uid\Uuid $id): ?Location
    {
        $location = null === $id ? null : $this->em->find(Location::class, $id);

        return null !== $location && $location->venue->id->equals($venue->id) ? $location : null;
    }

    /**
     * Remet à 0..n-1 les rangs d'une fratrie, dans l'ordre donné, sans toucher à la version des
     * emplacements (le rang d'un frère n'est pas une modification de ce frère).
     *
     * @param list<Location> $siblings
     */
    public function reindex(array $siblings): void
    {
        $connection = $this->em->getConnection();
        foreach ($siblings as $position => $sibling) {
            if ($sibling->position !== $position) {
                $connection->update('location', ['position' => $position], ['id' => $sibling->id->toRfc4122()]);
                $sibling->position = $position;
                $this->em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($sibling), 'position', $position);
            }
        }
    }
}
