<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use App\ApiResource\Activity\ActivityInput;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SubmitProposalInput
{
    /**
     * @param list<ProposalSuggestionInput> $suggestions
     */
    public function __construct(
        /** Une de mes activités ; ou `newActivity` pour la créer dans le même envoi. */
        public ?Uuid $activityId = null,
        #[Assert\Valid]
        public ?ActivityInput $newActivity = null,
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
