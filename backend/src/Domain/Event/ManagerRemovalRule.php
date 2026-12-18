<?php

declare(strict_types=1);

namespace App\Domain\Event;

/**
 * ROL-04 — retrait d'un gestionnaire : le dernier ne peut pas être retiré ; un gestionnaire ajouté
 * depuis moins de 7 jours ne peut pas en retirer un plus ancien.
 */
final class ManagerRemovalRule
{
    public const string LAST_MANAGER = 'last_manager';
    public const string TOO_RECENT = 'manager_too_recent';
    public const int SENIORITY_DAYS = 7;
    public const int MAX_MANAGERS = 20;

    /**
     * @param \DateTimeImmutable|null $actorAddedAt date d'ajout de l'auteur s'il est lui-même gestionnaire (nul : super-administrateur)
     *
     * @return self::LAST_MANAGER|self::TOO_RECENT|null motif du refus, ou nul si le retrait est permis
     */
    public static function refusal(?\DateTimeImmutable $actorAddedAt, \DateTimeImmutable $targetAddedAt, int $managerCount, \DateTimeImmutable $now): ?string
    {
        if ($managerCount <= 1) {
            return self::LAST_MANAGER;
        }
        if (null !== $actorAddedAt
            && $actorAddedAt > $now->modify(\sprintf('-%d days', self::SENIORITY_DAYS))
            && $targetAddedAt < $actorAddedAt) {
            return self::TOO_RECENT;
        }

        return null;
    }
}
