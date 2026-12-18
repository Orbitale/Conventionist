<?php

declare(strict_types=1);

namespace App\Tests\Security\World;

/**
 * Contribution d'un chantier au monde de référence de la matrice (docs/SECURITY.md §3).
 *
 * Chaque chantier dépose `tests/<Domaine>/World/<Nom>WorldContributor.php` (classe
 * `App\Tests\<Domaine>\World\<Nom>WorldContributor`, constructeur sans argument) : le fichier est
 * découvert automatiquement. Les contributions s'exécutent par `order()` croissant ; celle des
 * comptes (C1) vaut 0, celles des lieux 10, des évènements 20, puis 30 et plus.
 */
interface WorldContributor
{
    public function order(): int;

    /**
     * Crée les objets du chantier pour les associations A et B, les rattache aux comptes des
     * acteurs (`$world->user(Actor::GL)`) et les nomme (`$world->set('venueA', $venue)`).
     */
    public function build(MatrixWorld $world): void;

    /**
     * Met le monde dans un état de référence d'une ressource (« draft », « archived »…). Renvoie
     * vrai si l'état est géré par ce contributeur. L'état `default` n'appelle rien.
     */
    public function applyState(MatrixWorld $world, string $resource, string $state): bool;
}
