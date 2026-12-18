<?php

declare(strict_types=1);

namespace App\Security\Audit;

use App\Entity\AuditLog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Lecture paginée du journal d'audit, la plus récente d'abord. Sert au journal complet (INST-07)
 * et, par `scopeType` / `scopeId`, au journal d'un évènement (EVT-15) ou d'un lieu (LIEU-12) — dont
 * les représentations ne doivent pas reprendre l'adresse cliente (annexe B : SA seul).
 */
final readonly class AuditLogReader
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null, action?: string|null, actor?: Uuid|null, scopeType?: string|null, scopeId?: Uuid|null} $criteria
     *
     * @return array{list<AuditLog>, int} entrées de la page et nombre total
     */
    public function page(array $criteria, int $offset, int $limit): array
    {
        $qb = $this->em->createQueryBuilder()->from(AuditLog::class, 'a');

        if (null !== ($criteria['from'] ?? null)) {
            $qb->andWhere('a.occurredAt >= :from')->setParameter('from', self::utc($criteria['from']));
        }
        if (null !== ($criteria['to'] ?? null)) {
            $qb->andWhere('a.occurredAt < :to')->setParameter('to', self::utc($criteria['to']));
        }
        $action = $criteria['action'] ?? null;
        if (null !== $action && '' !== $action) {
            if (str_ends_with($action, '.')) {
                $qb->andWhere('a.action LIKE :action')->setParameter('action', addcslashes($action, '%_\\').'%');
            } else {
                $qb->andWhere('a.action = :action')->setParameter('action', $action);
            }
        }
        if (null !== ($criteria['actor'] ?? null)) {
            $qb->andWhere('IDENTITY(a.actor) = :actor')->setParameter('actor', $criteria['actor'], 'uuid');
        }
        if (null !== ($criteria['scopeType'] ?? null) && null !== ($criteria['scopeId'] ?? null)) {
            $qb->andWhere('a.scopeType = :scopeType AND a.scopeId = :scopeId')
                ->setParameter('scopeType', $criteria['scopeType'])
                ->setParameter('scopeId', $criteria['scopeId'], 'uuid');
        }

        $total = (int) (clone $qb)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();
        /** @var list<AuditLog> $items */
        $items = $qb->select('a', 'actor')->leftJoin('a.actor', 'actor')
            ->orderBy('a.occurredAt', 'DESC')->addOrderBy('a.id', 'DESC')
            ->setFirstResult($offset)->setMaxResults($limit)
            ->getQuery()->getResult();

        return [$items, $total];
    }

    /**
     * `occurred_at` est stocké en UTC sans décalage : une borne reçue en `+02:00` doit être convertie.
     */
    private static function utc(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->setTimezone(new \DateTimeZone('UTC'));
    }
}
