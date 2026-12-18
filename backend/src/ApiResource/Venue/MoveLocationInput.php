<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class MoveLocationInput
{
    public function __construct(
        #[Assert\PositiveOrZero]
        public int $position,
        #[Assert\Positive]
        public int $version,
        /** Nouveau parent (déplacer un stand vers une autre salle) ; inchangé si absent. */
        public ?Uuid $parentId = null,
    ) {
    }
}
