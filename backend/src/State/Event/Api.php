<?php

declare(strict_types=1);

namespace App\State\Event;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Outils communs aux providers et processors des évènements et du programme : nom de l'opération,
 * identifiants d'URL, verrou optimiste (RT-04), pagination d'une liste déjà filtrée à la source.
 */
final class Api
{
    /**
     * `operationId` du contrat : c'est lui qui aiguille providers et processors.
     */
    public static function operationId(Operation $operation): string
    {
        $openApi = $operation instanceof HttpOperation ? $operation->getOpenapi() : null;
        $id = $openApi instanceof \ApiPlatform\OpenApi\Model\Operation ? $openApi->getOperationId() : null;

        return $id ?? throw new \LogicException(\sprintf('Opération sans operationId : %s.', $operation->getName() ?? $operation::class));
    }

    public static function uuid(mixed $value): ?Uuid
    {
        if ($value instanceof Uuid) {
            return $value;
        }

        return \is_string($value) && Uuid::isValid($value) ? Uuid::fromString($value) : null;
    }

    public static function notFound(): NotFoundHttpException
    {
        return new NotFoundHttpException('Not Found');
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function request(array $context): Request
    {
        $request = $context['request'] ?? null;

        return $request instanceof Request ? $request : throw new \LogicException('Opération hors requête HTTP.');
    }

    /**
     * Paramètre de requête booléen (`dryRun=true`, `all=1`).
     *
     * @param array<string, mixed> $context
     */
    public static function flag(array $context, string $name): bool
    {
        return \in_array(strtolower(self::request($context)->query->getString($name)), ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * Champ du corps JSON lu **avant** la désérialisation (SEC-02 : la cible d'une écriture est
     * autorisée avant toute validation de la charge).
     *
     * @param array<string, mixed> $context
     */
    public static function bodyField(array $context, string $field): mixed
    {
        $body = json_decode(self::request($context)->getContent(), true);

        return \is_array($body) ? ($body[$field] ?? null) : null;
    }

    /**
     * Nom saisi, sans espaces autour ; un nom fait d'espaces est refusé (422 `name.blank`).
     */
    public static function name(string $name, string $field = 'name'): string
    {
        $clean = trim($name);
        if ('' === $clean) {
            Violations::fail([$field => 'name.blank']);
        }

        return $clean;
    }

    /**
     * RT-04 : une version périmée est refusée avec la version courante.
     */
    public static function checkVersion(int $current, int $given): void
    {
        if ($current !== $given) {
            throw self::stale($current);
        }
    }

    public static function stale(?int $current = null): ApiProblemException
    {
        return ApiProblemException::conflict('stale_object', 'L\'objet a été modifié entre-temps : rechargez-le.', null === $current ? [] : ['currentVersion' => $current]);
    }

    /**
     * Transaction d'écriture : les refus métier annulent sans fermer l'unité de travail ; une
     * modification concurrente détectée par Doctrine à l'écriture devient un 409 `stale_object`.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function transaction(EntityManagerInterface $em, callable $work): mixed
    {
        try {
            return Transaction::run($em, $work);
        } catch (OptimisticLockException) {
            throw self::stale();
        }
    }

    /**
     * Page d'une liste complète, déjà restreinte à ce que le demandeur peut lire (SEC-03).
     *
     * `$view` n'est appliquée qu'aux éléments de la page.
     *
     * @template T of object
     * @template V of object
     *
     * @param list<T>                    $items
     * @param array<string, mixed>       $context
     * @param callable(list<T>): list<V> $view
     *
     * @return TraversablePaginator<V>
     */
    public static function page(array $items, callable $view, Pagination $pagination, Operation $operation, array $context): TraversablePaginator
    {
        $limit = $pagination->getLimit($operation, $context);
        $offset = $pagination->getOffset($operation, $context);

        return new TraversablePaginator(new \ArrayIterator($view(\array_slice($items, $offset, $limit))), $pagination->getPage($context), $limit, \count($items));
    }
}
