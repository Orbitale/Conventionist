<?php

declare(strict_types=1);

namespace App\State\Activity;

use App\ApiResource\Activity\ActivityHostName;
use App\ApiResource\Activity\ActivityUpdateRequestForManager;
use App\ApiResource\Activity\MyActivity;
use App\ApiResource\Activity\MyActivityUpdateRequest;
use App\Domain\Activity\PublicContent;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\ActivityUpdateKind;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\RequestStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Vues des activités, une par audience (SEC-05) : animateurs (noms affichés des co-animateurs,
 * jamais leur adresse) et gestionnaires (demandes de mise à jour).
 */
final readonly class ActivityView
{
    public function __construct(private EntityManagerInterface $em, private ActivityReader $activities)
    {
    }

    /**
     * @param list<Activity> $activities
     *
     * @return list<MyActivity>
     */
    public function mine(array $activities, User $viewer): array
    {
        if ([] === $activities) {
            return [];
        }
        $hosts = $this->activities->hostsOf($activities);
        $proposals = $this->count(\sprintf('SELECT IDENTITY(o.activity) AS id, COUNT(o.id) AS total FROM %s o WHERE o.activity IN (:activities) AND o.status <> :status GROUP BY o.activity', Proposal::class), $activities, ProposalStatus::Withdrawn);
        $sessions = $this->count(\sprintf('SELECT IDENTITY(o.activity) AS id, COUNT(o.id) AS total FROM %s o WHERE o.activity IN (:activities) AND o.status = :status GROUP BY o.activity', Session::class), $activities, SessionStatus::Planned);
        $updates = $this->count(\sprintf('SELECT IDENTITY(o.activity) AS id, COUNT(o.id) AS total FROM %s o WHERE o.activity IN (:activities) AND o.status = :status GROUP BY o.activity', ActivityUpdateRequest::class), $activities, RequestStatus::Open);

        return array_map(static function (Activity $activity) use ($viewer, $hosts, $proposals, $sessions, $updates): MyActivity {
            $id = $activity->id->toRfc4122();

            return new MyActivity(
                id: $activity->id,
                name: $activity->name,
                type: $activity->type,
                proposable: $activity->proposable,
                hosts: array_map(static fn (ActivityHost $h): ActivityHostName => new ActivityHostName($h->id, $h->user->getDisplayName(), $h->user->getId()->equals($viewer->getId())), $hosts[$id] ?? []),
                proposalCount: $proposals[$id] ?? 0,
                sessionCount: $sessions[$id] ?? 0,
                pendingUpdateCount: $updates[$id] ?? 0,
                version: $activity->version,
                description: $activity->description,
                usualDurationMinutes: $activity->usualDurationMinutes,
                minParticipants: $activity->minParticipants,
                maxParticipants: $activity->maxParticipants,
                audience: $activity->audience,
                requiredEquipment: $activity->requiredEquipment,
                specialNeeds: $activity->specialNeeds,
            );
        }, $activities);
    }

    public function myUpdateRequest(ActivityUpdateRequest $request): MyActivityUpdateRequest
    {
        return new MyActivityUpdateRequest(
            id: $request->id,
            activityId: $request->activity->id,
            eventId: $request->event->id,
            eventName: $request->event->name,
            kind: $request->kind,
            status: $request->status,
            createdAt: $request->createdAt,
            decidedAt: $request->decidedAt,
        );
    }

    public function updateRequest(ActivityUpdateRequest $request): ActivityUpdateRequestForManager
    {
        $sessions = $this->activities->plannedSessions($request->activity, $request->event);
        // Contenu actuellement publié ; à défaut de séance planifiée, celui de la dernière séance connue.
        $reference = $sessions[0] ?? $this->em->getRepository(Session::class)->findOneBy(['activity' => $request->activity, 'event' => $request->event], ['createdAt' => 'DESC']);
        $current = null === $reference ? PublicContent::ofActivity($request->activity) : PublicContent::ofSession($reference);

        return new ActivityUpdateRequestForManager(
            id: $request->id,
            eventId: $request->event->id,
            activityId: $request->activity->id,
            kind: $request->kind,
            status: $request->status,
            sessionCount: \count($sessions),
            currentName: $current->name,
            currentType: $current->type,
            createdAt: $request->createdAt,
            currentDescription: $current->description,
            currentAudience: $current->audience,
            proposedName: $request->name,
            proposedDescription: $request->description,
            proposedType: $request->activityType,
            proposedAudience: $request->audience,
            hostDisplayName: ActivityUpdateKind::HostAdded === $request->kind ? $request->host?->getDisplayName() : null,
        );
    }

    /**
     * @param list<Activity> $activities
     *
     * @return array<string, int>
     */
    private function count(string $dql, array $activities, \BackedEnum $status): array
    {
        /** @var list<array{id: string, total: int|string}> $rows */
        $rows = $this->em->createQuery($dql)->setParameter('activities', $activities)->setParameter('status', $status)->getArrayResult();

        return array_map(intval(...), array_column($rows, 'total', 'id'));
    }
}
