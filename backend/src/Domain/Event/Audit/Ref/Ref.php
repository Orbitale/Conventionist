<?php

declare(strict_types=1);

namespace App\Domain\Event\Audit\Ref;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

/**
 * Référence d'un objet du domaine pour le journal d'audit (même principe que
 * `App\Domain\Venue\Audit\Ref\Ref`) : `AuditLogger` lit le type dans le nom court de la classe et
 * l'identifiant par `getId()`, alors que les entités du domaine exposent une propriété `id`.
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
