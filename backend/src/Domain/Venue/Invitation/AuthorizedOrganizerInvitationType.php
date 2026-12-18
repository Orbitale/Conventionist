<?php

declare(strict_types=1);

namespace App\Domain\Venue\Invitation;

use App\Account\Invitation\InvitationType;
use App\Domain\Venue\Access\VenueAccess;
use App\Domain\Venue\Audit\VenueAudit;
use App\Domain\Venue\Membership\VenueMembers;
use App\Entity\Invitation;
use App\Entity\User;
use App\Entity\Venue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Invitation à devenir organisateur autorisé d'un lieu (LIEU-11, ROL-04) : inviter et révoquer
 * exigent `VENUE_MANAGE`. Le droit donné se limite à créer des évènements sur le lieu (SEC-21).
 *
 * @implements InvitationType<Venue>
 */
final readonly class AuthorizedOrganizerInvitationType implements InvitationType
{
    public const string CODE = 'venue_authorized_organizer';

    public function __construct(private EntityManagerInterface $em, private VenueMembers $members, private VenueAccess $access)
    {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function manageAttribute(): string
    {
        return 'VENUE_MANAGE';
    }

    public function requiresRecentAuth(): bool
    {
        return false;
    }

    public function findTarget(Uuid $id): ?object
    {
        return $this->em->find(Venue::class, $id);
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
        $this->members->lock($target);
    }

    public function grant(object $target, User $user, Invitation $invitation): void
    {
        $this->members->addOrganizer($target, $user);
    }

    public function notifiedOnAcceptance(object $target): iterable
    {
        return $this->access->managers($target);
    }

    public function auditScope(object $target): object
    {
        return VenueAudit::ref($target);
    }
}
