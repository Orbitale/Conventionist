<?php

declare(strict_types=1);

namespace App\Security\Voter\Volunteer;

use App\Entity\ShiftWish;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Volunteer\VolunteerAccess;

/**
 * `SHIFT_WISH_DECIDE` : gestionnaire ; responsable de l'équipe du poste souhaité.
 * `SHIFT_WISH_OWN` : titulaire de la candidature, et lui seul (Q-b01 : pas le super-administrateur).
 *
 * @extends ObjectVoter<ShiftWish>
 */
final class ShiftWishVoter extends ObjectVoter
{
    public const string DECIDE = 'SHIFT_WISH_DECIDE';
    public const string OWN = 'SHIFT_WISH_OWN';

    public function __construct(private readonly VolunteerAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::DECIDE, self::OWN];
    }

    protected function subjectClass(): string
    {
        return ShiftWish::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }

        return self::OWN === $attribute
            ? true === $subject->volunteer->user?->getId()->equals($user->getId())
            : $this->access->operatesPost($subject->post, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return self::OWN !== $attribute && $this->access->allowsWrite($subject->volunteer->event);
    }
}
