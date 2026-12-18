<?php

declare(strict_types=1);

namespace App\State\Schedule;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * **Point d'extension** : réagir au déplacement ou à l'annulation d'une séance (PROG-04, PROG-08,
 * PROG-09), dans la transaction de l'opération. C3a annule lui-même les inscriptions actives
 * (« annulée par l'organisation ») et retire les liens des créneaux bénévoles ; les autres
 * domaines s'en servent pour le reste : notifications aux inscrits et aux bénévoles (NOTIF-04),
 * clôture des demandes ouvertes, état de la proposition. Toute classe qui implémente cette
 * interface est enregistrée automatiquement.
 */
#[AutoconfigureTag('app.session_change_listener')]
interface SessionChangeListener
{
    public function onSessionChange(SessionChange $change): void;
}
