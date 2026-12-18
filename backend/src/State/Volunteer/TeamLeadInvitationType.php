<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Account\Invitation\InvitationType;
use App\Domain\Volunteer\Audit\Ref\Event as EventRef;
use App\Entity\Invitation;
use App\Entity\TeamLead;
use App\Entity\User;
use App\Entity\VolunteerTeam;
use App\Security\Http\ApiProblemException;
use App\Security\Voter\Volunteer\VolunteerTeamVoter;
use App\State\Event\EventAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Invitation à devenir responsable d'équipe bénévole (BENO-01, ROL-04) ; 20 responsables au plus.
 *
 * @implements InvitationType<VolunteerTeam>
 */
final readonly class TeamLeadInvitationType implements InvitationType
{
    public const string CODE = 'team_lead';
    public const int MAX_LEADS = 20;

    public function __construct(private EntityManagerInterface $em, private EventAccess $events, private ClockInterface $clock)
    {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function manageAttribute(): string
    {
        return VolunteerTeamVoter::MANAGE;
    }

    /** SEC-24 vise les gestionnaires ; un responsable d'équipe n'en est pas un. */
    public function requiresRecentAuth(): bool
    {
        return false;
    }

    public function findTarget(Uuid $id): ?object
    {
        return $this->em->find(VolunteerTeam::class, $id);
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
        return $target->event;
    }

    public function lockForAcceptance(object $target): void
    {
        $this->events->lockForInvitation($target->event);
    }

    public function grant(object $target, User $user, Invitation $invitation): void
    {
        $leads = $this->em->getRepository(TeamLead::class);
        if (null !== $leads->findOneBy(['team' => $target, 'user' => $user])) {
            return;
        }
        if ($leads->count(['team' => $target]) >= self::MAX_LEADS) {
            throw ApiProblemException::conflict('limit_reached', 'Une équipe a 20 responsables au plus.');
        }
        $this->em->persist(new TeamLead($target, $user, $this->clock->now()));
        $this->em->flush();
    }

    public function notifiedOnAcceptance(object $target): iterable
    {
        foreach ($this->events->managers($target->event) as $manager) {
            yield $manager->user;
        }
    }

    public function auditScope(object $target): EventRef
    {
        return new EventRef($target->event->id);
    }
}
