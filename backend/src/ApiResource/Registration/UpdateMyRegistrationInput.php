<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateMyRegistrationInput
{
    /**
     * @param list<string> $companions
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Range(min: 1, max: 1000)]
        public int $partySize,
        #[Assert\Positive]
        public int $version,
        #[Assert\Count(max: 999)]
        #[Assert\All([new Assert\Length(max: 120)])]
        public array $companions = [],
    ) {
    }
}
