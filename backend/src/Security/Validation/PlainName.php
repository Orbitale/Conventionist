<?php

declare(strict_types=1);

namespace App\Security\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * Nom en texte brut (SEC-08, SEC-29, FS RT-02) : 120 caractères au plus, sans caractère de
 * contrôle, saut de ligne, caractère de direction Unicode ni URL. À poser sur tout champ « nom »
 * des DTO d'écriture.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class PlainName extends Constraint
{
    public const string TOO_LONG = 'name.too_long';
    public const string FORBIDDEN_CHARACTER = 'name.forbidden_character';
    public const string CONTAINS_URL = 'name.contains_url';

    public int $max = 120;
}
