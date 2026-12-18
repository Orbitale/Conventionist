<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ajout ponctuel depuis une population filtrée ; la liste n'est pas dynamique (BADGE-03).
 */
final readonly class AddBadgeEntriesFromSourceInput
{
    public function __construct(
        #[Assert\Choice(choices: ['volunteers', 'hosts', 'managers'])]
        public string $source,
        public ?Uuid $teamId = null,
        public ?Uuid $postId = null,
    ) {
    }
}
