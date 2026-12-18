<?php

declare(strict_types=1);

namespace App\State\Proposal;

use App\Domain\Proposal\ProposalTransitions;
use App\Entity\Enum\RequestStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Session;
use App\Entity\SessionCancellationRequest;
use App\Security\Session\CurrentSession;
use App\State\Schedule\SessionChange;
use App\State\Schedule\SessionChangeListener;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Suites d'une annulation de séance (PROG-09) : une demande d'annulation encore ouverte est
 * satisfaite ; une proposition dont toutes les séances sont annulées redevient « retenue ».
 */
final readonly class ProposalSessionListener implements SessionChangeListener
{
    public function __construct(private EntityManagerInterface $em, private CurrentSession $current, private ClockInterface $clock)
    {
    }

    public function onSessionChange(SessionChange $change): void
    {
        if (!$change->cancelled) {
            return;
        }
        foreach ($this->em->getRepository(SessionCancellationRequest::class)->findBy(['session' => $change->session, 'status' => RequestStatus::Open]) as $request) {
            $request->status = RequestStatus::Accepted;
            $request->decidedBy = $this->current->user();
            $request->decidedAt = $this->clock->now();
        }
        $proposal = $change->session->proposal;
        if (null !== $proposal) {
            $planned = $this->em->getRepository(Session::class)->count(['proposal' => $proposal, 'status' => SessionStatus::Planned]);
            $proposal->status = ProposalTransitions::afterCancellation($proposal->status, $planned);
        }
        $this->em->flush();
    }
}
