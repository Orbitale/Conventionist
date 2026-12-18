<?php

declare(strict_types=1);

namespace App\Account\Deletion;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Point d'extension de CPT-06 : chaque domaine déclare ce qui bloque la suppression d'un compte
 * (dernier gestionnaire d'un lieu ou d'un évènement, seul responsable d'une équipe, seul animateur
 * d'une séance à venir). Toute classe qui l'implémente est enregistrée automatiquement.
 */
#[AutoconfigureTag('app.account_deletion_blocker')]
interface AccountDeletionBlockerProvider
{
    /**
     * @return iterable<DeletionBlocker>
     */
    public function blockersFor(User $user): iterable;
}
