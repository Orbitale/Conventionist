<?php

declare(strict_types=1);

namespace App\Account\Deletion;

/**
 * Ce qui empêche de supprimer un compte (CPT-06), tel que renvoyé dans le 409 `has_dependents`.
 */
final readonly class DeletionBlocker
{
    /**
     * @param string      $code       motif stable : `last_manager`, `sole_team_lead`, `sole_host_of_upcoming_session`, `last_super_admin`
     * @param string      $objectType type de l'objet (`event`, `venue`, `team`, `session`, `instance`)
     * @param string|null $objectId   identifiant de l'objet, si le compte peut le lire
     * @param string      $label      nom de l'objet, pour la liste affichée
     */
    public function __construct(public string $code, public string $objectType, public ?string $objectId, public string $label)
    {
    }

    /**
     * @return array{code: string, objectType: string, objectId: string|null, label: string}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'objectType' => $this->objectType, 'objectId' => $this->objectId, 'label' => $this->label];
    }
}
