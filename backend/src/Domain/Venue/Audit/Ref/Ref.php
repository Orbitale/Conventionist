<?php

declare(strict_types=1);

namespace App\Domain\Venue\Audit\Ref;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

/**
 * Référence d'un objet du domaine pour le journal d'audit.
 *
 * `AuditLogger` lit le type dans le nom court de la classe et l'identifiant par `getId()` ; les
 * entités du domaine exposent une propriété `id`, sans accesseur. Ces références portent donc le
 * même nom court que l'entité (`Venue` → `venue`, `VenueMap` → `venue_map`) et l'accesseur attendu.
 * À supprimer le jour où `AuditLogger` lit aussi la propriété `id`.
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
