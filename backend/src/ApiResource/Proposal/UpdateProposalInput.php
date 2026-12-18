<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateProposalInput
{
    /**
     * @param list<ProposalSuggestionInput> $suggestions
     */
    public function __construct(
        #[Assert\Positive]
        public int $version,
        #[Assert\Range(min: 1, max: 50)]
        public int $desiredSessionCount = 1,
        #[Assert\Valid]
        #[Assert\Count(max: 10)]
        public array $suggestions = [],
        #[Assert\Length(max: 2000)]
        public ?string $message = null,
    ) {
    }
}
