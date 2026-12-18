<?php

declare(strict_types=1);

namespace App\Account\Invitation\Testing;

use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Voter **des tests seulement** : le propriétaire d'un « atelier » (son propre compte) le gère.
 * Exemple minimal d'un voter de domaine.
 *
 * @extends ObjectVoter<User>
 */
#[When(env: 'test')]
final class SandboxVoter extends ObjectVoter
{
    public const string MANAGE = 'TEST_SANDBOX_MANAGE';

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return User::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $subject->getId()->equals($user->getId());
    }
}
