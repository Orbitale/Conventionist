<?php

declare(strict_types=1);

namespace App\State\Activity;

use App\Account\Admin\AccountRelation;
use App\Account\Admin\AccountRelationsProvider;
use App\Account\Deletion\AccountDeletionBlockerProvider;
use App\Account\Deletion\AccountDeletionHandler;
use App\Account\Deletion\DeletionBlocker;
use App\Account\Export\AccountDataExporter;
use App\Account\Invitation\InvitationManager;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\RequestStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Cycle de vie d'un compte (CPT-06, INST-05) côté activités et propositions :
 *
 *  - refus de suppression si le compte est **seul animateur** d'une activité encore placée à venir
 *    (les séances dont il est seul animateur affiché sont signalées par C3a) ;
 *  - à la suppression, il quitte ses activités partagées. Une activité dont il est seul animateur
 *    est effacée avec ses propositions non placées ; si une séance l'a utilisée, elle reste pour
 *    l'historique (PROG-R6), sans animateur et non proposable ;
 *  - export : ses activités et propositions.
 */
final readonly class ActivityAccountHooks implements AccountDeletionBlockerProvider, AccountDeletionHandler, AccountDataExporter, AccountRelationsProvider
{
    public function __construct(
        private EntityManagerInterface $em,
        private ActivityReader $activities,
        private InvitationManager $invitations,
        private ClockInterface $clock,
    ) {
    }

    public function blockersFor(User $user): iterable
    {
        /** @var list<Activity> $activities */
        $activities = $this->em->createQueryBuilder()
            ->select('a')->from(Activity::class, 'a')
            ->where(\sprintf('EXISTS (SELECT 1 FROM %s h WHERE h.activity = a AND h.user = :user)', ActivityHost::class))
            ->andWhere(\sprintf('NOT EXISTS (SELECT 1 FROM %s o WHERE o.activity = a AND o.user <> :user)', ActivityHost::class))
            ->andWhere(\sprintf('EXISTS (SELECT 1 FROM %s s WHERE s.activity = a AND s.status = :planned AND s.startsAt > :now)', Session::class))
            // Déjà signalée par la séance elle-même quand il en est aussi le seul animateur affiché.
            ->andWhere(\sprintf('NOT EXISTS (SELECT 1 FROM %1$s x JOIN x.session xs WHERE xs.activity = a AND x.user = :user AND xs.status = :planned AND xs.startsAt > :now AND NOT EXISTS (SELECT 1 FROM %1$s y WHERE y.session = x.session AND y.user IS NOT NULL AND y.user <> :user))', SessionHost::class))
            ->andWhere('a.organizerEvent IS NULL')
            ->setParameter('user', $user)->setParameter('planned', SessionStatus::Planned)->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('a.name', 'ASC')
            ->getQuery()->getResult();
        foreach ($activities as $activity) {
            yield new DeletionBlocker('last_host', 'Activity', $activity->id->toRfc4122(), $activity->name);
        }
    }

    public function onAccountDeletion(User $user): void
    {
        foreach ($this->em->getRepository(ActivityUpdateRequest::class)->findBy(['host' => $user, 'status' => RequestStatus::Open]) as $request) {
            $this->em->remove($request);
        }
        foreach ($this->em->getRepository(ActivityHost::class)->findBy(['user' => $user]) as $row) {
            $activity = $row->activity;
            $alone = 1 === \count($this->activities->hosts($activity));
            $this->em->remove($row);
            if (!$alone || null !== $activity->organizerEvent) {
                continue;
            }
            $this->invitations->revokeAllForTarget(CoHostInvitationType::CODE, $activity);
            foreach ($this->em->getRepository(ActivityUpdateRequest::class)->findBy(['activity' => $activity, 'status' => RequestStatus::Open]) as $request) {
                $this->em->remove($request);
            }
            if (0 < $this->em->getRepository(Session::class)->count(['activity' => $activity])) {
                $activity->proposable = false;
                $activity->specialNeeds = null;
                foreach ($this->em->getRepository(Proposal::class)->findBy(['activity' => $activity]) as $proposal) {
                    if (ProposalStatus::Placed !== $proposal->status) {
                        $proposal->status = ProposalStatus::Withdrawn;
                    }
                    $proposal->message = null;
                }
                continue;
            }
            foreach ($this->em->getRepository(Proposal::class)->findBy(['activity' => $activity]) as $proposal) {
                $this->em->remove($proposal);
            }
            $this->em->flush();
            $this->em->remove($activity);
        }
        $this->em->flush();
    }

    public function section(): string
    {
        return 'activities';
    }

    public function export(User $user): array
    {
        $activities = $this->activities->activitiesOf($user);
        $proposals = [];
        foreach ([] === $activities ? [] : $this->em->getRepository(Proposal::class)->findBy(['activity' => $activities], ['createdAt' => 'ASC', 'id' => 'ASC']) as $proposal) {
            $proposals[$proposal->activity->id->toRfc4122()][] = [
                'eventName' => $proposal->event->name,
                'status' => $proposal->status->value,
                'desiredSessionCount' => $proposal->desiredSessionCount,
                'message' => $proposal->message,
                'organizerMessage' => $proposal->organizerMessage,
                'createdAt' => $proposal->createdAt->format(\DATE_ATOM),
            ];
        }

        return array_map(static fn (Activity $activity): array => [
            'id' => $activity->id->toRfc4122(),
            'name' => $activity->name,
            'type' => $activity->type->value,
            'description' => $activity->description,
            'usualDurationMinutes' => $activity->usualDurationMinutes,
            'minParticipants' => $activity->minParticipants,
            'maxParticipants' => $activity->maxParticipants,
            'audience' => $activity->audience,
            'requiredEquipment' => $activity->requiredEquipment,
            'specialNeeds' => $activity->specialNeeds,
            'proposals' => $proposals[$activity->id->toRfc4122()] ?? [],
        ], $activities);
    }

    public function relationsOf(User $user): iterable
    {
        foreach ($this->activities->activitiesOf($user) as $activity) {
            yield new AccountRelation('activity_host', 'activity', $activity->id->toRfc4122(), $activity->name);
        }
    }
}
