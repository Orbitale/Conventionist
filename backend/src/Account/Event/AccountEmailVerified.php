<?php

declare(strict_types=1);

namespace App\Account\Event;

use App\Entity\User;

/**
 * Émis quand un compte prouve la possession de son adresse : vérification initiale, changement
 * d'e-mail confirmé, compte créé depuis une invitation de compte.
 *
 * Point d'extension de CPT-08 : les domaines y rattachent au compte les inscriptions et
 * candidatures **confirmées par lien** à la même adresse canonique (jamais rien d'autre, SEC-22).
 */
final readonly class AccountEmailVerified
{
    public function __construct(public User $user)
    {
    }
}
