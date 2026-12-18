<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Une personne d'un évènement : compte ou adresse.
 */
final readonly class RegistrantSelectionInput
{
    public function __construct(
        public ?Uuid $userId = null,
        #[Assert\Email]
        #[Assert\Length(max: 254)]
        public ?string $email = null,
        #[Assert\Length(max: 2000)]
        public ?string $reason = null,
    ) {
    }
}
