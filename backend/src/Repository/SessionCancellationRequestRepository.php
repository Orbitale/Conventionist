<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SessionCancellationRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SessionCancellationRequest>
 */
final class SessionCancellationRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SessionCancellationRequest::class);
    }
}
