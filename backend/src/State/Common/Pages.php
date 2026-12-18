<?php

declare(strict_types=1);

namespace App\State\Common;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;

/**
 * Collections paginées (RT-08 : 30 par défaut, 100 au plus) à partir d'une requête déjà filtrée à
 * la source (SEC-03).
 */
final readonly class Pages
{
    public function __construct(private Pagination $pagination)
    {
    }

    /**
     * @template TEntity of object
     * @template TView of object
     *
     * @param QueryBuilder                         $qb        requête sélectionnant l'entité racine, ordonnée
     * @param string                               $countExpr expression de comptage (`COUNT(v.id)`)
     * @param class-string<TEntity>                $class     entité sélectionnée
     * @param callable(list<TEntity>): list<TView> $map
     * @param array<string, mixed>                 $context
     *
     * @return TraversablePaginator<TView>
     */
    public function of(QueryBuilder $qb, string $countExpr, string $class, callable $map, Operation $operation, array $context): TraversablePaginator
    {
        $count = (clone $qb)->select($countExpr)->resetDQLPart('orderBy');
        // Un paramètre qui ne servait qu'au tri ou à la sélection n'a plus d'emploi dans le comptage.
        $dql = $count->getDQL();
        $count->setParameters($count->getParameters()->filter(static fn (Parameter $p): bool => 1 === preg_match('/:'.preg_quote((string) $p->getName(), '/').'\b/', $dql)));
        $total = (int) $count->getQuery()->getSingleScalarResult();
        $limit = $this->pagination->getLimit($operation, $context);
        $rows = [];
        foreach ($qb->setFirstResult($this->pagination->getOffset($operation, $context))->setMaxResults($limit)->getQuery()->toIterable() as $row) {
            if ($row instanceof $class) {
                $rows[] = $row;
            }
        }

        return new TraversablePaginator(new \ArrayIterator($map($rows)), $this->pagination->getPage($context), $limit, $total);
    }

    /**
     * Pagination d'une liste déjà construite en mémoire (bornée par nature).
     *
     * @template TView of object
     *
     * @param list<TView>          $items
     * @param array<string, mixed> $context
     *
     * @return TraversablePaginator<TView>
     */
    public function ofList(array $items, Operation $operation, array $context): TraversablePaginator
    {
        $limit = $this->pagination->getLimit($operation, $context);
        $offset = $this->pagination->getOffset($operation, $context);

        return new TraversablePaginator(new \ArrayIterator(\array_slice($items, $offset, $limit)), $this->pagination->getPage($context), $limit, \count($items));
    }
}
