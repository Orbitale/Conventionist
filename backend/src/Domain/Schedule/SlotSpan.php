<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * Créneau vu par la règle de chevauchement (PROG-R2) : une période sur un emplacement, dont on
 * connaît la lignée (de l'étage à l'emplacement visé).
 */
final readonly class SlotSpan
{
    /**
     * @param string                 $id        identifiant du créneau (libre pour un créneau pas encore créé)
     * @param non-empty-list<string> $path      identifiants de l'étage jusqu'à l'emplacement visé, inclus
     * @param bool                   $exclusive « occupe tout l'emplacement »
     */
    public function __construct(
        public string $id,
        public array $path,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public bool $exclusive = true,
    ) {
    }

    public function locationId(): string
    {
        return $this->path[array_key_last($this->path)];
    }

    /**
     * Vrai si ce créneau vise un ancêtre strict de l'emplacement de l'autre.
     */
    public function isAbove(self $other): bool
    {
        $own = $this->locationId();

        return $own !== $other->locationId() && \in_array($own, $other->path, true);
    }
}
