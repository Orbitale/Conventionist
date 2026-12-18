<?php

declare(strict_types=1);

namespace App\Security\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * Adresse e-mail acceptable sous forme canonique (SEC-23). Le code de traitement doit ensuite
 * passer la valeur par `EmailCanonicalizer::canonicalize()`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class EmailAddress extends Constraint
{
    public const string INVALID = 'email.invalid';

    public string $message = self::INVALID;
}
