<?php

declare(strict_types=1);

namespace App\Domain\Registration\Audit\Ref;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

/**
 * Identité d'une entité pour le journal : `AuditLogger` lit le type dans le nom court de la classe
 * et l'identifiant dans `getId()`, que les entités à propriété `$id` publique n'ont pas.
 */
#[Exclude]
abstract readonly class Ref
{
    final public function __construct(private Uuid $id)
    {
    }

    public function getId(): Uuid
    {
        return $this->id;
    }
}
