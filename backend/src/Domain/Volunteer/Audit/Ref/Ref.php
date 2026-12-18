<?php

declare(strict_types=1);

namespace App\Domain\Volunteer\Audit\Ref;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

/**
 * Référence d'un objet pour le journal : `AuditLogger` lit le type dans le nom court de la classe et
 * l'identifiant par `getId()`, que les entités du domaine n'ont pas (même contournement que
 * `App\Domain\Venue\Audit\Ref`). À supprimer le jour où `AuditLogger` lit la propriété `id`.
 */
#[Exclude]
abstract readonly class Ref
{
    final public function __construct(private Uuid $id)
    {
    }

    final public function getId(): Uuid
    {
        return $this->id;
    }
}
