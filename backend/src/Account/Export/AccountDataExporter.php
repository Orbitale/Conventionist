<?php

declare(strict_types=1);

namespace App\Account\Export;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Point d'extension de « Mes données » (CPT-06) : chaque domaine ajoute une section au fichier
 * JSON. Uniquement les données saisies par ou sur le compte — jamais les notes internes, jamais les
 * données d'autres personnes. Toute classe qui l'implémente est enregistrée automatiquement.
 */
#[AutoconfigureTag('app.account_data_exporter')]
interface AccountDataExporter
{
    /**
     * Nom de la section dans le fichier (`registrations`, `volunteering`, `activities`…).
     */
    public function section(): string;

    /**
     * @return array<array-key, mixed> données sérialisables en JSON
     */
    public function export(User $user): array;
}
