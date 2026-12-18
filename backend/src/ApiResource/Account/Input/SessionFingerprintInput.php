<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Empreinte d'un jeton de session : seul le détenteur du jeton peut la calculer, et elle ne
 * permet que de révoquer la session — jamais de s'authentifier.
 */
final class SessionFingerprintInput
{
    /** SHA-256 du jeton de session, en hexadécimal minuscule (64 caractères). */
    #[Assert\NotBlank]
    #[Assert\Regex('/^[0-9a-f]{64}$/')]
    public string $tokenHash = '';
}
