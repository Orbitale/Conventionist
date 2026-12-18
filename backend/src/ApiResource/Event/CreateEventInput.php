<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use App\ApiResource\Common\Rules;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateEventInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        /** Lieu dont l'auteur est GL ou organisateur autorisé (ROL-03) ; sinon 404. */
        public Uuid $venueId,
        /** Heure locale de l'évènement avec son décalage (RT-01). */
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        #[Assert\Timezone]
        public string $timezone,
        #[Assert\Length(max: 10000)]
        public ?string $description = null,
        public bool $proposalsOpen = false,
        public bool $registrationsOpen = false,
        public bool $volunteerApplicationsOpen = false,
    ) {
    }
}
