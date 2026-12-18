<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class GenerateBadgesInput
{
    /**
     * @param list<Uuid>|null $entryIds
     */
    public function __construct(
        /** Sélection à imprimer ; tout le type si absent (500 au plus, sinon 409). */
        #[Assert\Count(min: 1, max: 500)]
        public ?array $entryIds = null,
    ) {
    }
}
