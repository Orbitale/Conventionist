<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\VolunteerPost;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<VolunteerPost>
 */
final class VolunteerPostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VolunteerPost::class);
    }
}
