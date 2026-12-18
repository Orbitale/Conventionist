<?php

declare(strict_types=1);

namespace App\Account\Admin;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Point d'extension de la fiche de compte (INST-05) : chaque domaine liste les objets gérés, les
 * équipes dirigées et les activités du compte. Toute classe qui l'implémente est enregistrée
 * automatiquement.
 */
#[AutoconfigureTag('app.account_relations_provider')]
interface AccountRelationsProvider
{
    /**
     * @return iterable<AccountRelation>
     */
    public function relationsOf(User $user): iterable;
}
