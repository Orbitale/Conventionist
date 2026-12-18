<?php

declare(strict_types=1);

namespace App\State\Activity;

use App\Account\Invitation\InvitationType;
use App\Domain\Activity\ActivityLimits;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\Invitation;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Voter\Activity\ActivityVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Invitation « co-animateur » (PROP-03, ROL-04). À l'acceptation, le compte devient animateur de
 * l'activité (10 co-animateurs au plus) ; pour les séances déjà placées, une demande `host_added`
 * est ouverte par évènement : il n'y apparaît et n'accède aux inscrits qu'après validation du
 * gestionnaire (PROP-14). Une activité de l'organisation a son propre type (`guest_host`).
 *
 * @implements InvitationType<Activity>
 */
final readonly class CoHostInvitationType implements InvitationType
{
    public const string CODE = 'co_host';

    public function __construct(
        private EntityManagerInterface $em,
        private ActivityReader $activities,
        private ActivityUpdates $updates,
        private Locks $locks,
        private ClockInterface $clock,
    ) {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function manageAttribute(): string
    {
        return ActivityVoter::HOST;
    }

    public function requiresRecentAuth(): bool
    {
        return false;
    }

    public function findTarget(Uuid $id): ?object
    {
        $activity = $this->em->find(Activity::class, $id);

        return null === $activity || null !== $activity->organizerEvent ? null : $activity;
    }

    public function targetId(object $target): Uuid
    {
        return $target->id;
    }

    public function targetLabel(object $target): string
    {
        return $target->name;
    }

    public function authority(object $target): object
    {
        return $target;
    }

    public function lockForAcceptance(object $target): void
    {
        $this->locks->activity($target);
    }

    public function grant(object $target, User $user, Invitation $invitation): void
    {
        $hosts = $this->activities->hosts($target);
        if (array_any($hosts, static fn (ActivityHost $h): bool => $h->user === $user)) {
            return;
        }
        if (!ActivityLimits::canAddHost(\count($hosts))) {
            throw ApiProblemException::conflict('limit_reached', 'Une activité a 10 co-animateurs au plus.', ['limit' => ActivityLimits::CO_HOSTS_PER_ACTIVITY]);
        }
        $this->em->persist(new ActivityHost($target, $user, $this->clock->now()));
        $this->updates->hostAdded($target, $user, $invitation->getInviter() ?? $user);
        $this->em->flush();
    }

    public function notifiedOnAcceptance(object $target): iterable
    {
        return $this->activities->activeHosts($target);
    }

    public function auditScope(object $target): ?object
    {
        return null;
    }
}
