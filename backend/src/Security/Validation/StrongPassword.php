<?php

declare(strict_types=1);

namespace App\Security\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * Mot de passe conforme à la politique de SEC-04 (`App\Security\Password\PasswordPolicy`).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class StrongPassword extends Constraint
{
}
