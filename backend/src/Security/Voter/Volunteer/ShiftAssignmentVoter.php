<?php

declare(strict_types=1);

namespace App\Security\Voter\Volunteer;

use App\Domain\Event\EventLifecycle;
use App\Entity\ShiftAssignment;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Volunteer\VolunteerAccess;

/**
 * `SHIFT_ASSIGNMENT_MANAGE` : gestionnaire ; responsable de l'équipe du poste.
 * `SHIFT_ASSIGNMENT_HOST_CHECK` : les mêmes, et l'animateur **validé** de la séance liée au créneau,
 * sur un évènement publié (PROP-11) ; la fenêtre de ± 2 h est un conflit, pas un refus d'accès.
 * `SHIFT_ASSIGNMENT_OWN` : titulaire de la candidature, et lui seul (Q-b01).
 *
 * @extends ObjectVoter<ShiftAssignment>
 */
final class ShiftAssignmentVoter extends ObjectVoter
{
    public const string MANAGE = 'SHIFT_ASSIGNMENT_MANAGE';
    public const string HOST_CHECK = 'SHIFT_ASSIGNMENT_HOST_CHECK';
    public const string OWN = 'SHIFT_ASSIGNMENT_OWN';

    public function __construct(private readonly VolunteerAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE, self::HOST_CHECK, self::OWN];
    }

    protected function subjectClass(): string
    {
        return ShiftAssignment::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }
        if (self::OWN === $attribute) {
            return true === $subject->volunteer->user?->getId()->equals($user->getId());
        }
        if ($this->access->operatesPost($subject->shift->post, $user)) {
            return true;
        }
        $session = $subject->shift->session;

        return self::HOST_CHECK === $attribute && null !== $session
            && EventLifecycle::isPublic($session->event->status)
            && $this->access->isValidatedHost($session, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return self::OWN !== $attribute && $this->access->allowsWrite($subject->shift->event);
    }
}
