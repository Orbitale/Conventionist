<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Sort d'un créneau bénévole lié à une séance déplacée (PROG-08).
 */
final readonly class LinkedShiftDecisionInput
{
    public function __construct(
        public Uuid $shiftId,
        /** Décaler du même écart, laisser tel quel, retirer le lien. */
        #[Assert\Choice(choices: ['shift', 'keep', 'unlink'])]
        public string $action,
    ) {
    }
}
