<?php

declare(strict_types=1);

namespace App\Security\Validation;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class PlainNameValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof PlainName) {
            throw new UnexpectedTypeException($constraint, PlainName::class);
        }
        if (null === $value || '' === $value) {
            return;
        }
        if (!\is_string($value)) {
            $this->context->buildViolation(PlainName::FORBIDDEN_CHARACTER)->setCode(PlainName::FORBIDDEN_CHARACTER)->addViolation();

            return;
        }

        foreach (self::violations($value, $constraint->max) as $code) {
            $this->context->buildViolation($code)->setCode($code)->addViolation();
        }
    }

    /**
     * @return list<string> codes des règles enfreintes
     */
    public static function violations(string $value, int $max = 120): array
    {
        $codes = [];
        if (mb_strlen($value) > $max) {
            $codes[] = PlainName::TOO_LONG;
        }
        if (!mb_check_encoding($value, 'UTF-8') || 1 === preg_match(Rules::NAME_CONTROL, $value)) {
            $codes[] = PlainName::FORBIDDEN_CHARACTER;
        }
        if (1 === preg_match(Rules::NAME_URL, $value)) {
            $codes[] = PlainName::CONTAINS_URL;
        }

        return $codes;
    }
}
