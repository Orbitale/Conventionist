<?php

declare(strict_types=1);

namespace App\Tests\Proposal\World;

use App\Entity\Enum\RequestStatus;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\ProposalSuggestion;
use App\Entity\Session;
use App\Entity\SessionCancellationRequest;
use App\Entity\TimeSlot;
use App\Tests\Activity\World\HostedWorld;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\World\MatrixWorld;
use App\Tests\Security\World\WorldContributor;

/**
 * Monde de référence C3b, propositions et demandes d'annulation.
 *
 * | Nom | Contenu |
 * |---|---|
 * | `proposalA` (complétée) | deux suggestions : `timeSlotEmptyA`, et une plage libre avec `locationRoomA` |
 * | `cancellationRequestA` | ouverte, `sessionA`, par AN, avec motif |
 * | `cancellationRequestOldA` | refusée, même séance (`decisionMessage`, `decidedAt`) |
 * | `cancellationRequestB` | ouverte, `sessionHostedB` |
 */
final class ProposalWorldContributor implements WorldContributor
{
    private const array STATUSES = ['submitted', 'shortlisted', 'declined', 'withdrawn'];

    public function order(): int
    {
        return 31;
    }

    public function build(MatrixWorld $world): void
    {
        $em = $world->em();
        $now = $world->now();
        $eventA = HostedWorld::event($world, 'eventA');
        $proposal = HostedWorld::object($world, 'proposalA', Proposal::class);
        $onSlot = new ProposalSuggestion($proposal);
        $onSlot->timeSlot = HostedWorld::object($world, 'timeSlotEmptyA', TimeSlot::class);
        $em->persist($onSlot);
        $free = new ProposalSuggestion($proposal);
        $free->startsAt = $eventA->startsAt->modify('+1 hour');
        $free->endsAt = $eventA->startsAt->modify('+2 hours');
        $free->preferredLocation = HostedWorld::object($world, 'locationRoomA', Location::class);
        $free->position = 1;
        $em->persist($free);

        $open = $this->request($world, 'cancellationRequestA', 'sessionA');
        $open->requestedBy = $world->user(Actor::AN);
        $old = $this->request($world, 'cancellationRequestOldA', 'sessionA');
        $old->requestedBy = $world->user(Actor::AN);
        $old->status = RequestStatus::Declined;
        $old->decisionMessage = 'La séance est attendue';
        $old->decidedBy = $world->user(Actor::GE);
        $old->decidedAt = $now;
        $this->request($world, 'cancellationRequestB', 'sessionHostedB');
        $em->flush();
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        if (!\in_array($resource, ['proposal', 'session-cancellation-request'], true)) {
            return false;
        }
        $world->em()->flush();
        $handled = true;
        if ('proposal' === $resource && (\in_array($state, self::STATUSES, true) || 'proposals_closed' === $state)) {
            HostedWorld::deleteSessionsOfActivityA($world);
            HostedWorld::update($world, 'proposal', 'proposalA', ['status' => 'proposals_closed' === $state ? 'submitted' : $state]);
            if ('proposals_closed' === $state) {
                HostedWorld::update($world, 'event', 'eventA', ['proposals_deadline' => HostedWorld::sql($world->now()->modify('-1 hour'))]);
            }
        } elseif ('decided' === $state) {
            HostedWorld::update($world, 'session_cancellation_request', 'cancellationRequestA', ['status' => 'declined', 'decided_at' => HostedWorld::sql($world->now())]);
        } elseif ('session_started' === $state) {
            HostedWorld::startSessionA($world);
        } else {
            $handled = HostedWorld::eventState($world, $state);
        }
        $world->em()->clear();

        return $handled;
    }

    private function request(MatrixWorld $world, string $name, string $session): SessionCancellationRequest
    {
        $request = new SessionCancellationRequest(HostedWorld::object($world, $session, Session::class), $world->now());
        $request->reason = 'Empêchement';
        $world->em()->persist($request);
        $world->set($name, $request);

        return $request;
    }
}
