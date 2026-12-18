<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Entity\Enum\RequestStatus;
use App\Entity\VolunteerRequest;
use App\Security\Session\CurrentSession;
use App\State\Schedule\SessionChange;
use App\State\Schedule\SessionChangeListener;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Une séance bouge ou est annulée (PROG-08, PROG-09) : seuls les bénévoles dont **leur** créneau
 * change sont prévenus (NOTIF-04) ; à l'annulation, les demandes de bénévoles encore ouvertes se
 * ferment, et les autres gestionnaires apprennent quels créneaux ont perdu leur lien (BENO-R2).
 */
final readonly class ShiftSessionChangeListener implements SessionChangeListener
{
    public function __construct(
        private EntityManagerInterface $em,
        private VolunteerReader $reader,
        private VolunteerNotifier $notifier,
        private CurrentSession $session,
        private ClockInterface $clock,
    ) {
    }

    public function onSessionChange(SessionChange $change): void
    {
        if ($change->notify) {
            foreach ($change->shiftedShifts as $shift) {
                foreach ($this->reader->activeAssignments($shift) as $assignment) {
                    $this->notifier->assignment($assignment, 'assignment_changed');
                }
            }
        }
        if (!$change->cancelled) {
            return;
        }

        foreach ($this->em->getRepository(VolunteerRequest::class)->findBy(['session' => $change->session, 'status' => RequestStatus::Open]) as $request) {
            $request->status = RequestStatus::Declined;
            $request->decisionMessage = $change->reason;
            $request->decidedBy = $this->session->user();
            $request->decidedAt = $this->clock->now();
        }
        if ([] !== $change->unlinkedShifts) {
            $this->notifier->managers($change->session->event, 'shifts_unlinked', [
                'session' => $change->session->title,
                'event' => $change->session->event->name,
                'count' => (string) \count($change->unlinkedShifts),
            ], $this->session->user());
        }
    }
}
