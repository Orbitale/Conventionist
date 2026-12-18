<?php

declare(strict_types=1);

namespace App\Security\Doctrine;

use App\Security\Http\ApiProblemException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Transaction qui tolère les refus métier : contrairement à `EntityManager::wrapInTransaction()`,
 * une `ApiProblemException` (409, 403…) annule la transaction **sans fermer** l'unité de travail.
 * Le code appelé lève ses refus avant de modifier quoi que ce soit. Toute autre erreur ferme
 * l'unité de travail, comme le fait Doctrine.
 */
final class Transaction
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function run(EntityManagerInterface $em, callable $work): mixed
    {
        $connection = $em->getConnection();
        $connection->beginTransaction();
        try {
            $result = $work();
            $em->flush();
            $connection->commit();

            return $result;
        } catch (ApiProblemException $refusal) {
            $connection->rollBack();

            throw $refusal;
        } catch (\Throwable $error) {
            $em->close();
            $connection->rollBack();

            throw $error;
        }
    }
}
