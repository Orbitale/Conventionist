<?php

declare(strict_types=1);

namespace App\Account\Deletion;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Point d'extension de CPT-06 : effets de la suppression d'un compte dans un domaine (annuler les
 * inscriptions à venir, retirer candidatures et propositions non placées, retirer les rôles
 * contextuels, anonymiser inscriptions et candidatures passées). Appelé **dans la transaction** de
 * suppression, avant l'anonymisation du compte : `$user` porte encore son adresse et son nom. Ne
 * pas appeler `flush()` hors besoin, ne pas envoyer d'e-mail au compte (le mécanisme s'en charge).
 *
 * La ligne `User` n'est jamais supprimée : elle est anonymisée en place (« Compte supprimé »), les
 * relations vers elle restent valides.
 */
#[AutoconfigureTag('app.account_deletion_handler')]
interface AccountDeletionHandler
{
    public function onAccountDeletion(User $user): void;
}
