<?php

declare(strict_types=1);

namespace App\State\Common;

use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;

/**
 * Verrou optimiste (RT-04) : toute modification transmet la `version` lue ; une version périmée
 * est refusée par un 409 `stale_object` qui donne la version courante. Rien n'est écrasé.
 */
final class Versions
{
    public static function stale(int $currentVersion): ApiProblemException
    {
        return ApiProblemException::conflict('stale_object', 'L\'objet a changé : rechargez-le.', ['currentVersion' => $currentVersion]);
    }

    /**
     * @param object{version: int} $entity
     */
    public static function check(object $entity, int $version): void
    {
        if ($entity->version !== $version) {
            throw self::stale($entity->version);
        }
    }

    /**
     * Transaction dont la validation est protégée par la colonne de version : si un autre écrivain
     * est passé entre la lecture et l'écriture, la base refuse et l'opération répond `stale_object`.
     *
     * @template T
     *
     * @param object{version: int} $entity
     * @param callable(): T        $work
     *
     * @return T
     */
    public static function guarded(EntityManagerInterface $em, object $entity, int $version, callable $work): mixed
    {
        self::check($entity, $version);
        try {
            return Transaction::run($em, $work);
        } catch (OptimisticLockException) {
            throw self::stale($version + 1);
        }
    }

    /**
     * Écriture atomique protégée par la version, hors unité de travail : `UPDATE … SET …,
     * version = version + 1 WHERE id = :id AND version = :version`. Sert quand la modification ne
     * passe pas (ou pas seulement) par les champs de l'entité : rang, parent, composition. Lève
     * `stale_object` si la ligne a changé entre-temps. L'appelant relit ensuite l'entité.
     *
     * @param object{version: int, id: \Symfony\Component\Uid\Uuid} $entity
     * @param array<string, mixed>                                  $set    colonnes à écrire
     * @param array<string, string|\Doctrine\DBAL\ParameterType>    $types
     */
    public static function bump(Connection $connection, string $table, object $entity, int $version, array $set = [], array $types = []): void
    {
        $assignments = ['version = version + 1'];
        $parameters = ['__id' => $entity->id->toRfc4122(), '__version' => $version];
        foreach ($set as $column => $value) {
            $assignments[] = \sprintf('%s = :%s', $column, $column);
            $parameters[$column] = $value;
        }
        $affected = $connection->executeStatement(\sprintf('UPDATE %s SET %s WHERE id = :__id AND version = :__version', $table, implode(', ', $assignments)), $parameters, $types);
        if (1 !== $affected) {
            $current = $connection->fetchOne(\sprintf('SELECT version FROM %s WHERE id = :id', $table), ['id' => $entity->id->toRfc4122()]);
            throw self::stale(is_numeric($current) ? (int) $current : $version + 1);
        }
    }
}
