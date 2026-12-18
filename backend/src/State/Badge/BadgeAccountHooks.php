<?php

declare(strict_types=1);

namespace App\State\Badge;

use App\Account\Deletion\AccountDeletionHandler;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Suppression d'un compte (CPT-06) : les badges à son nom disparaissent de toutes les listes, qu'il
 * y figure comme animateur, gestionnaire ou bénévole. Passe avant les autres domaines, qui coupent
 * le lien entre la fiche bénévole et le compte. Une ligne saisie à la main ou importée n'est
 * rattachée à personne : elle reste, sous la responsabilité du gestionnaire.
 */
#[AsTaggedItem(priority: 100)]
final readonly class BadgeAccountHooks implements AccountDeletionHandler
{
    public function __construct(private Connection $connection)
    {
    }

    public function onAccountDeletion(User $user): void
    {
        $this->connection->executeStatement(
            'DELETE FROM badge_entry WHERE host_user_id = :user OR volunteer_id IN (SELECT id FROM volunteer WHERE user_id = :user)',
            ['user' => $user->getId()->toRfc4122()],
        );
    }
}
