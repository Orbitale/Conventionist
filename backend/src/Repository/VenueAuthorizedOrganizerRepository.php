<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\VenueAuthorizedOrganizer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<VenueAuthorizedOrganizer>
 */
final class VenueAuthorizedOrganizerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VenueAuthorizedOrganizer::class);
    }
}
