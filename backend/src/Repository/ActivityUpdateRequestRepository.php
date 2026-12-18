<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ActivityUpdateRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ActivityUpdateRequest>
 */
final class ActivityUpdateRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ActivityUpdateRequest::class);
    }
}
