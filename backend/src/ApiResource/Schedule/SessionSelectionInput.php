<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SessionSelectionInput
{
    /**
     * @param list<Uuid> $sessionIds
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 500)]
        public array $sessionIds,
    ) {
    }
}
