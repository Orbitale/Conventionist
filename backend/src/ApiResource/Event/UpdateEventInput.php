<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use App\ApiResource\Common\Rules;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateEventInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        /** Identifiant d'URL ; réservé seulement à la publication (SEC-25). */
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::SLUG, message: 'slug.invalid')]
        public string $slug,
        #[Assert\Positive]
        public int $version,
        #[Assert\Length(max: 10000)]
        public ?string $description = null,
        #[Assert\Url(protocols: ['https'], requireTld: true)]
        #[Assert\Length(max: 500)]
        public ?string $ticketingUrl = null,
        /** Fichier envoyé par `uploadEventFile` pour cet évènement. */
        public ?Uuid $coverId = null,
        #[Assert\Email]
        #[Assert\Length(max: 254)]
        public ?string $contactEmail = null,
    ) {
    }
}
