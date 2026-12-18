<?php

declare(strict_types=1);

namespace App\Account\Admin;

/**
 * Un lien entre un compte et un objet, affiché sur la fiche de compte (INST-05).
 */
final readonly class AccountRelation
{
    /**
     * @param string $kind       nature du lien : `venue_manager`, `event_manager`, `team_lead`, `activity_host`…
     * @param string $objectType type de l'objet (`venue`, `event`, `team`, `activity`)
     */
    public function __construct(public string $kind, public string $objectType, public string $objectId, public string $label)
    {
    }
}
