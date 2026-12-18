<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Entity\Registration;

/**
 * Suite donnée à une demande sans compte : décide de l'e-mail, jamais de la réponse (INS-04). Tout
 * à nul : adresse bloquée, aucun e-mail.
 */
final readonly class RegistrationRequest
{
    public function __construct(
        public ?Registration $registration = null,
        #[\SensitiveParameter]
        public ?string $token = null,
        public ?Registration $existing = null,
        public bool $limitReached = false,
    ) {
    }
}
