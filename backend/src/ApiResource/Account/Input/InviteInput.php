<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

/**
 * Invitation à un rôle contextuel (ROL-04). Validée par le processor **après** l'autorisation
 * (SEC-02) : un acteur sans droit sur l'objet reçoit 404 même avec une charge invalide.
 */
final class InviteInput
{
    /** Code du type d'invitation : `venue_manager`, `event_manager`, `team_lead`, `co_host`… */
    public string $type = '';

    /** Identifiant de l'objet cible (lieu, évènement, équipe, activité…). */
    public string $targetId = '';

    public string $email = '';
}
