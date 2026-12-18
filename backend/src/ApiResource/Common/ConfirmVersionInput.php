<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Opération demandant une confirmation explicite quand elle a des effets sur des tiers.
 */
final readonly class ConfirmVersionInput
{
    public function __construct(
        #[Assert\Positive]
        public int $version,
        public bool $confirm = false,
    ) {
    }
}
