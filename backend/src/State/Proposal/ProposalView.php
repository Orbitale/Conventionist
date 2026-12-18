<?php

declare(strict_types=1);

namespace App\State\Proposal;

use App\ApiResource\Proposal\MyProposal;
use App\ApiResource\Proposal\MySessionCancellationRequest;
use App\ApiResource\Proposal\ProposableSlot;
use App\ApiResource\Proposal\ProposalForManager;
use App\ApiResource\Proposal\ProposalSessionRef;
use App\ApiResource\Proposal\SessionCancellationRequestForManager;
use App\Domain\Event\EventLifecycle;
use App\Entity\ActivityHost;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\SessionCancellationRequest;
use App\Entity\TimeSlot;
use App\State\Activity\ActivityReader;
use App\State\Schedule\ScheduleReader;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Vues des propositions et des demandes d'annulation, une par audience (SEC-05). Aucune adresse,
 * jamais : les gestionnaires voient le nom affiché des animateurs.
 */
final readonly class ProposalView
{
    public function __construct(
        private EntityManagerInterface $em,
        private ScheduleReader $reader,
        private ActivityReader $activities,
        private Suggestions $suggestions,
    ) {
    }

    /**
     * @param list<Proposal> $proposals
     *
     * @return list<MyProposal>
     */
    public function mine(array $proposals): array
    {
        $sessions = $this->sessions($proposals);

        return array_map(function (Proposal $proposal) use ($sessions): MyProposal {
            $available = EventLifecycle::isPublic($proposal->event->status);

            return new MyProposal(
                id: $proposal->id,
                activityId: $proposal->activity->id,
                activityName: $proposal->activity->name,
                eventId: $proposal->event->id,
                eventName: $proposal->event->name,
                eventSlug: $proposal->event->slug,
                eventAvailable: $available,
                timezone: $proposal->event->timezone,
                status: $proposal->status,
                desiredSessionCount: $proposal->desiredSessionCount,
                suggestions: $this->suggestions->views($proposal, false),
                // SEC-25 : évènement dépublié ou archivé, il ne reste à l'animateur que sa proposition.
                sessions: $available ? $sessions[$proposal->id->toRfc4122()] ?? [] : [],
                createdAt: $proposal->createdAt,
                version: $proposal->version,
                message: $proposal->message,
                organizerMessage: $proposal->organizerMessage,
            );
        }, $proposals);
    }

    /**
     * @param list<Proposal> $proposals
     *
     * @return list<ProposalForManager>
     */
    public function forManager(array $proposals): array
    {
        $sessions = $this->sessions($proposals);
        $hosts = $this->activities->hostsOf(array_map(static fn (Proposal $p) => $p->activity, $proposals));

        return array_map(function (Proposal $proposal) use ($sessions, $hosts): ProposalForManager {
            $activity = $proposal->activity;

            return new ProposalForManager(
                id: $proposal->id,
                eventId: $proposal->event->id,
                status: $proposal->status,
                desiredSessionCount: $proposal->desiredSessionCount,
                activityId: $activity->id,
                activityName: $activity->name,
                activityType: $activity->type,
                hosts: array_map(static fn (ActivityHost $h): string => $h->user->getDisplayName(), $hosts[$activity->id->toRfc4122()] ?? []),
                suggestions: $this->suggestions->views($proposal, true),
                sessions: $sessions[$proposal->id->toRfc4122()] ?? [],
                createdAt: $proposal->createdAt,
                version: $proposal->version,
                message: $proposal->message,
                organizerMessage: $proposal->organizerMessage,
                activityDescription: $activity->description,
                usualDurationMinutes: $activity->usualDurationMinutes,
                minParticipants: $activity->minParticipants,
                maxParticipants: $activity->maxParticipants,
                audience: $activity->audience,
                requiredEquipment: $activity->requiredEquipment,
                specialNeeds: $activity->specialNeeds,
            );
        }, $proposals);
    }

    public function proposableSlot(TimeSlot $slot): ProposableSlot
    {
        $zone = new \DateTimeZone($slot->event->timezone);

        return new ProposableSlot(
            id: $slot->id,
            startsAt: $slot->startsAt->setTimezone($zone),
            endsAt: $slot->endsAt->setTimezone($zone),
            locationId: $slot->location->id,
            locationFullName: $this->reader->fullName($slot->location),
            equipment: $slot->equipment,
        );
    }

    public function myCancellation(SessionCancellationRequest $request): MySessionCancellationRequest
    {
        return new MySessionCancellationRequest(
            id: $request->id,
            sessionId: $request->session->id,
            status: $request->status,
            createdAt: $request->createdAt,
            reason: $request->reason,
            decisionMessage: $request->decisionMessage,
            decidedAt: $request->decidedAt,
        );
    }

    public function cancellation(SessionCancellationRequest $request): SessionCancellationRequestForManager
    {
        $session = $request->session;
        $zone = new \DateTimeZone($session->event->timezone);

        return new SessionCancellationRequestForManager(
            id: $request->id,
            sessionId: $session->id,
            sessionTitle: $session->title,
            startsAt: $session->startsAt->setTimezone($zone),
            endsAt: $session->endsAt->setTimezone($zone),
            requestedByName: $request->requestedBy?->getDisplayName() ?? '—',
            status: $request->status,
            createdAt: $request->createdAt,
            reason: $request->reason,
        );
    }

    /**
     * @param list<Proposal> $proposals
     *
     * @return array<string, list<ProposalSessionRef>> par proposition, chronologiques
     */
    private function sessions(array $proposals): array
    {
        if ([] === $proposals) {
            return [];
        }
        $refs = [];
        foreach ($this->em->getRepository(Session::class)->findBy(['proposal' => $proposals], ['startsAt' => 'ASC', 'id' => 'ASC']) as $session) {
            if (null === $session->proposal) {
                continue;
            }
            $zone = new \DateTimeZone($session->event->timezone);
            $refs[$session->proposal->id->toRfc4122()][] = new ProposalSessionRef(
                id: $session->id,
                startsAt: $session->startsAt->setTimezone($zone),
                endsAt: $session->endsAt->setTimezone($zone),
                locationFullName: $this->reader->fullName($session->location),
                status: $session->status,
            );
        }

        return $refs;
    }
}
