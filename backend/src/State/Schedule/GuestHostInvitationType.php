<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\Account\Invitation\InvitationType;
use App\Domain\Event\Audit\EventAudit;
use App\Domain\Schedule\Seats;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\Enum\SessionStatus;
use App\Entity\Invitation;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Voter\OrganizationActivityVoter;
use App\State\Event\EventAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Invitation « animateur invité » d'une activité de l'organisation (PROG-05, ROL-04). À
 * l'acceptation, le compte devient animateur de l'activité **et** animateur validé de ses séances
 * planifiées non commencées : ce sont les gestionnaires, validateurs de l'activité, qui l'ont
 * invité. Inviter, lister et révoquer exigent `ORGANIZATION_ACTIVITY_MANAGE`.
 *
 * @implements InvitationType<Activity>
 */
final readonly class GuestHostInvitationType implements InvitationType
{
    public const string CODE = 'guest_host';
    /** Annexe A : co-animateurs par activité. */
    public const int MAX_HOSTS = 10;

    public function __construct(private EntityManagerInterface $em, private EventAccess $access, private ClockInterface $clock)
    {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function manageAttribute(): string
    {
        return OrganizationActivityVoter::MANAGE;
    }

    public function requiresRecentAuth(): bool
    {
        return false;
    }

    public function findTarget(Uuid $id): ?object
    {
        $activity = $this->em->find(Activity::class, $id);

        return null === $activity || null === $activity->organizerEvent ? null : $activity;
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
        return $target->organizerEvent ?? $target;
    }

    public function lockForAcceptance(object $target): void
    {
        if (null !== $target->organizerEvent) {
            $this->access->lockForInvitation($target->organizerEvent);
        }
    }

    public function grant(object $target, User $user, Invitation $invitation): void
    {
        $now = $this->clock->now();
        if (null === $this->em->getRepository(ActivityHost::class)->findOneBy(['activity' => $target, 'user' => $user])) {
            if ($this->em->getRepository(ActivityHost::class)->count(['activity' => $target]) >= self::MAX_HOSTS) {
                throw ApiProblemException::conflict('host_limit', 'Une activité a 10 animateurs au plus.', ['limit' => self::MAX_HOSTS]);
            }
            $this->em->persist(new ActivityHost($target, $user, $now));
        }
        foreach ($this->em->getRepository(Session::class)->findBy(['activity' => $target, 'status' => SessionStatus::Planned]) as $session) {
            if (Seats::hasStarted($session->startsAt, $now) || null !== $this->em->getRepository(SessionHost::class)->findOneBy(['session' => $session, 'user' => $user])) {
                continue;
            }
            $host = new SessionHost($session, $user->getDisplayName());
            $host->user = $user;
            $host->position = \count($this->em->getRepository(SessionHost::class)->findBy(['session' => $session]));
            $this->em->persist($host);
        }
        $this->em->flush();
    }

    public function notifiedOnAcceptance(object $target): iterable
    {
        if (null === $target->organizerEvent) {
            return;
        }
        foreach ($this->access->managers($target->organizerEvent) as $manager) {
            yield $manager->user;
        }
    }

    public function auditScope(object $target): ?object
    {
        return null === $target->organizerEvent ? null : EventAudit::scope($target->organizerEvent);
    }
}
