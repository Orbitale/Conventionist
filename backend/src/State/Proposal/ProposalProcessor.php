<?php

declare(strict_types=1);

namespace App\State\Proposal;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\MessageVersionInput;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Proposal\MyProposal;
use App\ApiResource\Proposal\PlaceProposalInput;
use App\ApiResource\Proposal\ProposalForManager;
use App\ApiResource\Proposal\SubmitProposalInput;
use App\ApiResource\Proposal\UpdateProposalInput;
use App\ApiResource\Schedule\SessionForManager;
use App\Domain\Event\EventLifecycle;
use App\Domain\Proposal\ProposalTransitions;
use App\Domain\Registration\Audit\HostingAudit;
use App\Entity\Activity;
use App\Entity\Enum\DigestKind;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\TimeSlot;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Activity\ActivityReader;
use App\State\Activity\ActivityWriter;
use App\State\Activity\Locks;
use App\State\Event\Api;
use App\State\Schedule\ScheduleView;
use App\State\Schedule\SessionPlacement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Écritures sur les propositions : envoi, modification et retrait par l'animateur (PROP-04,
 * PROP-06) ; décisions et placement par les gestionnaires (PROP-07). Rien n'entre au programme
 * sans placement explicite, qui passe par `SessionPlacement` (C3a).
 *
 * @implements ProcessorInterface<mixed, MyProposal|ProposalForManager|SessionForManager>
 */
final readonly class ProposalProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ProposalView $view,
        private ScheduleView $scheduleView,
        private Suggestions $suggestions,
        private SessionPlacement $placement,
        private ActivityReader $activities,
        private ActivityWriter $writer,
        private Locks $locks,
        private ManagerDigest $digest,
        private HostMailer $mailer,
        private CurrentSession $session,
        private HostingAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MyProposal|ProposalForManager|SessionForManager
    {
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();
        $id = Api::operationId($operation);

        if ($data instanceof SubmitProposalInput) {
            $proposal = Api::transaction($this->em, fn (): Proposal => $this->submit($this->em->find(Event::class, $uuid) ?? throw Api::notFound(), $data, $this->session->requireUser()));

            return $this->view->mine([$proposal])[0];
        }
        if ($data instanceof PlaceProposalInput) {
            $session = Api::transaction($this->em, fn (): Session => $this->place($this->proposal($uuid), $data));
            $this->mailer->send($this->activities->activeHosts($session->activity), 'proposal_placed', $session->event, ['object' => $session->activity->name] + $this->mailer->sessionParameters($session));

            return $this->scheduleView->sessionForManager($session);
        }
        if ($data instanceof MessageVersionInput) {
            $shortlist = 'shortlistProposal' === $id;
            $proposal = Api::transaction($this->em, fn (): Proposal => $this->decide($this->proposal($uuid), $data, $shortlist));
            $this->mailer->send($this->activities->activeHosts($proposal->activity), $shortlist ? 'proposal_shortlisted' : 'proposal_declined', $proposal->event, ['object' => $proposal->activity->name], $proposal->organizerMessage);

            return $this->view->forManager([$proposal])[0];
        }
        if ($data instanceof VersionInput && 'reopenProposal' === $id) {
            return $this->view->forManager([Api::transaction($this->em, fn (): Proposal => $this->reopen($this->proposal($uuid), $data))])[0];
        }
        if ($data instanceof UpdateProposalInput) {
            return $this->view->mine([Api::transaction($this->em, fn (): Proposal => $this->update($this->proposal($uuid), $data))])[0];
        }
        if ($data instanceof VersionInput) {
            return $this->view->mine([Api::transaction($this->em, fn (): Proposal => $this->withdraw($this->proposal($uuid), $data))])[0];
        }

        throw new \LogicException(\sprintf('Opération non prise en charge : %s.', $id));
    }

    private function proposal(Uuid $id): Proposal
    {
        return $this->em->find(Proposal::class, $id) ?? throw Api::notFound();
    }

    /**
     * PROP-04. L'activité d'autrui a déjà été refusée par le voter (404) avant toute validation.
     */
    private function submit(Event $event, SubmitProposalInput $input, User $user): Proposal
    {
        if (!EventLifecycle::isOpenUntil($event->proposalsOpen, $event->proposalsDeadline, $event->endsAt, $this->clock->now())) {
            throw ApiProblemException::conflict('proposals_closed', 'Les propositions sont fermées pour cet évènement.');
        }
        if ((null === $input->activityId) === (null === $input->newActivity)) {
            Violations::fail(['activityId' => null === $input->activityId ? 'activity.required' : 'activity.ambiguous']);
        }
        $this->locks->key('proposals:'.$user->getId()->toRfc4122().':'.$event->id->toRfc4122());

        $activity = null;
        if (null !== $input->activityId) {
            $activity = $this->em->find(Activity::class, $input->activityId) ?? throw Api::notFound();
            $this->locks->activity($activity);
            if (null !== $activity->organizerEvent || !$this->activities->isHost($activity, $user)) {
                throw Api::notFound();
            }
            if (!$activity->proposable) {
                Violations::fail(['activityId' => 'activity.not_proposable']);
            }
            /** @var list<Proposal> $existing */
            $existing = $this->em->createQuery(\sprintf('SELECT p FROM %s p WHERE p.activity = :activity AND p.event = :event AND p.status <> :withdrawn', Proposal::class))
                ->setParameters(['activity' => $activity, 'event' => $event, 'withdrawn' => ProposalStatus::Withdrawn])->getResult();
            if ([] !== $existing) {
                throw ApiProblemException::conflict('proposal_exists', 'Cette activité est déjà proposée à cet évènement.', ['proposalId' => $existing[0]->id->toRfc4122()]);
            }
        }
        $active = (int) $this->em->createQuery(\sprintf('SELECT COUNT(p.id) FROM %s p WHERE p.event = :event AND p.submittedBy = :user AND p.status IN (:active)', Proposal::class))
            ->setParameters(['event' => $event, 'user' => $user, 'active' => ProposalTransitions::ACTIVE])->getSingleScalarResult();
        if ($active >= ProposalTransitions::ACTIVE_PER_ACCOUNT_AND_EVENT) {
            throw ApiProblemException::conflict('proposal_limit', '5 propositions actives au plus par évènement.', ['limit' => ProposalTransitions::ACTIVE_PER_ACCOUNT_AND_EVENT]);
        }
        $suggestions = $this->suggestions->check($event, $input->suggestions);
        if (null === $activity) {
            \assert(null !== $input->newActivity);
            $activity = $this->writer->create($user, $input->newActivity);
        }

        $proposal = new Proposal($activity, $event, $this->clock->now());
        $proposal->submittedBy = $user;
        $proposal->desiredSessionCount = $input->desiredSessionCount;
        $proposal->message = ActivityWriter::text($input->message);
        $this->em->persist($proposal);
        $this->em->flush();
        $this->suggestions->replace($proposal, $suggestions);
        $this->digest->add($event, DigestKind::NewProposal, $proposal->id);

        return $proposal;
    }

    /**
     * PROP-06 : tant qu'elle est envoyée, même après la date limite. Le message de l'organisation
     * laissé par une décision antérieure ne porte plus sur ce nouveau contenu : il est effacé.
     */
    private function update(Proposal $proposal, UpdateProposalInput $input): Proposal
    {
        Api::checkVersion($proposal->version, $input->version);
        $this->assertState(ProposalTransitions::canUpdate($proposal->status) && EventLifecycle::isPublic($proposal->event->status), $proposal);
        $version = $proposal->version;
        $kept = [];
        foreach ($this->suggestions->of($proposal) as $suggestion) {
            if (null !== $suggestion->timeSlot) {
                $kept[] = $suggestion->timeSlot->id->toRfc4122();
            }
        }
        $suggestions = $this->suggestions->check($proposal->event, $input->suggestions, $kept);
        $proposal->desiredSessionCount = $input->desiredSessionCount;
        $proposal->message = ActivityWriter::text($input->message);
        $proposal->organizerMessage = null;
        // Les suggestions n'appartiennent pas à la ligne versionnée : la version avance quand même.
        $this->locks->touch($proposal, $version);
        $this->suggestions->replace($proposal, $suggestions);

        return $proposal;
    }

    private function withdraw(Proposal $proposal, VersionInput $input): Proposal
    {
        Api::checkVersion($proposal->version, $input->version);
        $this->assertState(ProposalTransitions::canWithdraw($proposal->status) && EventLifecycle::isPublic($proposal->event->status), $proposal);
        $proposal->status = ProposalStatus::Withdrawn;
        $this->digest->add($proposal->event, DigestKind::ProposalWithdrawn, $proposal->id);

        return $proposal;
    }

    private function decide(Proposal $proposal, MessageVersionInput $input, bool $shortlist): Proposal
    {
        Api::checkVersion($proposal->version, $input->version);
        $this->assertState($shortlist ? ProposalTransitions::canShortlist($proposal->status) : ProposalTransitions::canDecline($proposal->status), $proposal);
        $proposal->status = $shortlist ? ProposalStatus::Shortlisted : ProposalStatus::Declined;
        $proposal->organizerMessage = ActivityWriter::text($input->message);
        $proposal->decidedAt = $this->clock->now();
        $this->audit->log($shortlist ? 'proposal.proposal.shortlisted' : 'proposal.proposal.declined', $proposal, scope: $proposal->event);

        return $proposal;
    }

    private function reopen(Proposal $proposal, VersionInput $input): Proposal
    {
        Api::checkVersion($proposal->version, $input->version);
        $this->assertState(ProposalTransitions::canReopen($proposal->status), $proposal);
        $proposal->status = ProposalStatus::Submitted;
        $proposal->decidedAt = null;
        $this->audit->log('proposal.proposal.reopened', $proposal, scope: $proposal->event);

        return $proposal;
    }

    /**
     * PROP-07 : sur un créneau vide de cet évènement, ou sur un créneau créé pour l'occasion.
     */
    private function place(Proposal $proposal, PlaceProposalInput $input): Session
    {
        $event = $proposal->event;
        $this->placement->lock($event);
        $this->em->refresh($proposal);
        Api::checkVersion($proposal->version, $input->version);
        $this->assertState(ProposalTransitions::canPlace($proposal->status), $proposal);
        if ((null === $input->timeSlotId) === (null === $input->newSlot)) {
            Violations::fail(['timeSlotId' => null === $input->timeSlotId ? 'time_slot.required' : 'time_slot.ambiguous']);
        }
        if (null !== $input->newSlot) {
            $new = $input->newSlot;
            try {
                $location = $this->placement->assertLocation($event, $this->em->find(Location::class, $new->locationId));
                $slot = $this->placement->createSlot($event, $location, $new->startsAt, $new->endsAt, $new->exclusive);
            } catch (ApiProblemException $refusal) {
                throw self::prefixed($refusal, 'newSlot.');
            }
        } else {
            $slot = $this->em->find(TimeSlot::class, $input->timeSlotId);
            if (null === $slot || !$slot->event->id->equals($event->id)) {
                // SEC-07 : un créneau d'un autre évènement n'existe pas ici.
                Violations::fail(['timeSlotId' => 'time_slot.unknown']);
            }
        }
        $session = $this->placement->place($slot, $proposal->activity, $proposal);
        $proposal->status = ProposalStatus::Placed;
        $proposal->decidedAt = $this->clock->now();
        $this->audit->log('proposal.proposal.placed', $proposal, ['sessionId' => $session->id->toRfc4122()], scope: $event);

        return $session;
    }

    /**
     * Les règles de créneau nomment `locationId`, `startsAt`, `endsAt` : ici, champs de `newSlot`.
     */
    private static function prefixed(ApiProblemException $refusal, string $prefix): ApiProblemException
    {
        if (422 !== $refusal->getStatusCode() || !\is_array($refusal->data['violations'] ?? null)) {
            return $refusal;
        }
        $violations = array_map(static fn (mixed $v): mixed => \is_array($v) && \is_string($v['propertyPath'] ?? null) ? ['propertyPath' => $prefix.$v['propertyPath']] + $v : $v, $refusal->data['violations']);

        return new ApiProblemException(422, $refusal->problemCode, $refusal->getMessage(), ['violations' => $violations] + $refusal->data);
    }

    private function assertState(bool $allowed, Proposal $proposal): void
    {
        if (!$allowed) {
            throw ApiProblemException::conflict('invalid_state', 'L\'état de la proposition ne permet pas cette action.', ['status' => $proposal->status->value]);
        }
    }
}
