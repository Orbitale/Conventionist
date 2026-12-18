<?php

declare(strict_types=1);

namespace App\Security\Validation;

use App\Account\Email\EmailCanonicalizer;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class EmailAddressValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof EmailAddress) {
            throw new UnexpectedTypeException($constraint, EmailAddress::class);
        }
        if (null === $value || '' === $value) {
            return;
        }
        if (!\is_string($value) || null === EmailCanonicalizer::tryCanonicalize($value)) {
            $this->context->buildViolation($constraint->message)->setCode(EmailAddress::INVALID)->addViolation();
        }
    }
}
