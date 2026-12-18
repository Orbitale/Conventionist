<?php

declare(strict_types=1);

namespace App\Security\Validation;

use App\Security\Password\PasswordPolicy;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class StrongPasswordValidator extends ConstraintValidator
{
    public function __construct(private readonly PasswordPolicy $policy)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof StrongPassword) {
            throw new UnexpectedTypeException($constraint, StrongPassword::class);
        }
        if (!\is_string($value) || '' === $value) {
            return;
        }

        $inputs = [];
        $object = $this->context->getObject();
        foreach (['email', 'displayName'] as $property) {
            if (\is_object($object) && property_exists($object, $property) && \is_string($object->{$property} ?? null)) {
                $inputs[] = $object->{$property};
            }
        }

        $code = $this->policy->violation($value, $inputs);
        if (null !== $code) {
            $this->context->buildViolation($code)->setCode($code)->addViolation();
        }
    }
}
