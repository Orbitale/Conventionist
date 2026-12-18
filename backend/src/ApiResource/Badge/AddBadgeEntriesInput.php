<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Une ligne, ou plusieurs noms collés (un par ligne côté interface).
 */
final readonly class AddBadgeEntriesInput
{
    /**
     * @param list<BadgeEntryInput> $entries
     */
    public function __construct(
        #[Assert\Valid]
        #[Assert\Count(min: 1, max: 2000)]
        public array $entries,
    ) {
    }
}
