<?php

declare(strict_types=1);

namespace App\State\Event;

/**
 * Ce que renvoie un provider avant une écriture (`PUT`, `DELETE`) : la preuve que la cible existe.
 * Le processor recharge l'entité lui-même, sous verrou quand il le faut.
 */
final readonly class WriteTarget
{
    public function __construct(public string $id)
    {
    }
}
