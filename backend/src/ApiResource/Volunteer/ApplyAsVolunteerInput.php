<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\ApiResource\Common\Rules;
use App\ApiResource\Common\TimeRangeInput;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ApplyAsVolunteerInput
{
    /**
     * @param list<TimeRangeInput> $availabilities
     * @param list<ShiftWishInput> $wishes
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        /** Obligatoire sans session. */
        #[Assert\Email]
        #[Assert\Length(max: 254)]
        public ?string $email = null,
        #[Assert\Length(max: 30)]
        #[Assert\Regex(pattern: Rules::PHONE, message: 'phone.invalid')]
        public ?string $phone = null,
        #[Assert\Length(max: 2000)]
        public ?string $skills = null,
        #[Assert\Valid]
        #[Assert\Count(max: 100)]
        public array $availabilities = [],
        #[Assert\Length(max: 2000)]
        public ?string $availabilityComment = null,
        #[Assert\Length(max: 2000)]
        public ?string $message = null,
        /** « Peu importe, placez-moi où il y a besoin ». */
        public bool $anywhere = false,
        #[Assert\Valid]
        #[Assert\Count(max: 50)]
        public array $wishes = [],
        #[Assert\Choice(choices: Rules::LOCALES)]
        public string $locale = 'fr',
        #[Assert\Length(max: 200)]
        public ?string $website = null,
    ) {
    }
}
