<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Traitement d'un souhait (BENO-06).
 */
final readonly class AcceptShiftWishInput
{
    public function __construct(
        /** Affecter au créneau souhaité ; créer un créneau à la plage proposée ; ajuster un créneau existant ; affecter à un créneau voisin. */
        #[Assert\Choice(choices: ['assign', 'create_shift', 'adjust_shift', 'assign_other'])]
        public string $mode,
        /** Créneau visé pour `adjust_shift` et `assign_other`. */
        public ?Uuid $shiftId = null,
        /** Horaires du créneau créé ou ajusté. */
        public ?\DateTimeImmutable $startsAt = null,
        public ?\DateTimeImmutable $endsAt = null,
        public bool $forceAvailability = false,
    ) {
    }
}
