<?php

declare(strict_types=1);

namespace App\State\Activity;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

/**
 * Page d'une liste déjà restreinte à la source (SEC-03) : seules les lignes de la page sont lues et
 * mises en forme (RT-08).
 */
final readonly class QueryPage
{
    public function __construct(private Pagination $pagination)
    {
    }

    /**
     * @template TEntity of object
     * @template TView of object
     *
     * @param class-string<TEntity>                $class   entité sélectionnée
     * @param callable(list<TEntity>): list<TView> $view    mise en forme de la page
     * @param array<string, mixed>                 $context
     *
     * @return TraversablePaginator<TView>
     */
    public function of(QueryBuilder $qb, string $class, callable $view, Operation $operation, array $context): TraversablePaginator
    {
        $limit = $this->pagination->getLimit($operation, $context);
        $qb->setFirstResult($this->pagination->getOffset($operation, $context))->setMaxResults($limit);
        $paginator = new Paginator($qb->getQuery(), false);
        $items = [];
        foreach ($paginator as $item) {
            if ($item instanceof $class) {
                $items[] = $item;
            }
        }

        return new TraversablePaginator(new \ArrayIterator($view($items)), $this->pagination->getPage($context), $limit, \count($paginator));
    }
}
