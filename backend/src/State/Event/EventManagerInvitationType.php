<?php

declare(strict_types=1);

namespace App\State\Event;

use App\Account\Invitation\InvitationType;
use App\Domain\Event\Audit\EventAudit;
use App\Domain\Event\ManagerRemovalRule;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Invitation;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Voter\EventVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Invitation « gestionnaire d'évènement » (EVT-08, ROL-04) : inviter, lister et révoquer exigent
 * `EVENT_MANAGE` et la ré-authentification (SEC-24) ; l'acceptation crée la ligne `EventManager`,
 * dans la limite de 20 gestionnaires par évènement.
 *
 * @implements InvitationType<Event>
 */
final readonly class EventManagerInvitationType implements InvitationType
{
    public const string CODE = 'event_manager';

    public function __construct(private EntityManagerInterface $em, private EventAccess $access, private ClockInterface $clock, private EventAudit $audit)
    {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function manageAttribute(): string
    {
        return EventVoter::MANAGE;
    }

    public function requiresRecentAuth(): bool
    {
        return true;
    }

    public function findTarget(Uuid $id): ?object
    {
        return $this->em->find(Event::class, $id);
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
        $this->access->lockForInvitation($target);
    }

    public function grant(object $target, User $user, Invitation $invitation): void
    {
        if ($this->access->isManager($target, $user)) {
            return;
        }
        if (\count($this->access->managers($target)) >= ManagerRemovalRule::MAX_MANAGERS) {
            throw ApiProblemException::conflict('manager_limit', 'Un évènement a au plus 20 gestionnaires.', ['limit' => ManagerRemovalRule::MAX_MANAGERS]);
        }
        $this->em->persist(new EventManager($target, $user, $this->clock->now()));
        $this->em->flush();
        $this->audit->log('event.manager.added', $target, $user, actor: $user);
    }

    public function notifiedOnAcceptance(object $target): iterable
    {
        foreach ($this->access->managers($target) as $manager) {
            yield $manager->user;
        }
    }

    public function auditScope(object $target): object
    {
        return EventAudit::scope($target);
    }
}
