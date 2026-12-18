<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\MessageInput;
use App\ApiResource\Volunteer\AcceptShiftWishInput;
use App\ApiResource\Volunteer\ShiftAssignmentView;
use App\ApiResource\Volunteer\ShiftWishView;
use App\Entity\Enum\WishStatus;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\VolunteerShift;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Common\SubjectProvider;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Traiter les souhaits (BENO-06) : affecter au créneau souhaité, créer un créneau à la plage
 * proposée, ajuster un créneau existant, affecter à un créneau voisin, ou décliner. Un souhait
 * n'engage jamais seul (BEN-09).
 *
 * @implements ProcessorInterface<mixed, ShiftAssignmentView|ShiftWishView>
 */
final readonly class ShiftWishProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerAccess $access,
        private VolunteerReader $reader,
        private VolunteerView $view,
        private ShiftAssigner $assigner,
        private VolunteerShiftProcessor $shifts,
        private StaffingLock $lock,
        private VolunteerNotifier $notifier,
        private CurrentSession $session,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ShiftAssignmentView|ShiftWishView
    {
        $wish = $this->subjects->require(ShiftWish::class, $uriVariables);
        if ($data instanceof AcceptShiftWishInput) {
            return $this->view->assignment($this->accept($wish, $data));
        }
        \assert($data instanceof MessageInput);
        Api::transaction($this->em, function () use ($wish): void {
            $this->lock->acquire($wish->volunteer->event, $wish);
            self::assertPending($wish);
            $wish->status = WishStatus::Declined;
            $wish->decidedAt = $this->clock->now();
        });
        $this->notifier->wishDeclined($wish, VolunteerApplications::text($data->message));

        return $this->view->wish($wish);
    }

    private static function assertPending(ShiftWish $wish): void
    {
        if (WishStatus::Pending !== $wish->status) {
            throw ApiProblemException::conflict('invalid_state', 'Ce souhait a déjà été traité.', ['status' => $wish->status->value]);
        }
    }

    private function accept(ShiftWish $wish, AcceptShiftWishInput $input): ShiftAssignment
    {
        $rescheduled = null;
        $assignment = Api::transaction($this->em, function () use ($wish, $input, &$rescheduled): ShiftAssignment {
            $this->lock->acquire($wish->volunteer->event, $wish, $wish->volunteer);
            self::assertPending($wish);
            $startsAt = $input->startsAt ?? $wish->startsAt;
            $endsAt = $input->endsAt ?? $wish->endsAt;
            switch ($input->mode) {
                case 'assign':
                    $shift = $wish->shift ?? Violations::fail(['mode' => 'wish.no_shift']);
                    $this->em->refresh($shift);
                    break;
                case 'create_shift':
                    $shift = $this->shifts->create($wish->post, $startsAt, $endsAt, 1, null, false, null);
                    break;
                case 'adjust_shift':
                    $shift = $this->shift($wish, $input->shiftId);
                    if ($shift->post !== $wish->post) {
                        Violations::fail(['shiftId' => 'shift.unknown']);
                    }
                    VolunteerShiftProcessor::assertRange($startsAt, $endsAt);
                    if ($this->assigner->reschedule($shift, $startsAt, $endsAt)) {
                        $rescheduled = $shift;
                    }
                    $this->em->flush();
                    break;
                default:
                    $shift = $this->shift($wish, $input->shiftId);
            }

            return $this->assigner->assign($shift, $wish->volunteer, $this->session->requireUser(), $input->forceAvailability, $wish);
        });

        $this->notifier->assignment($assignment, 'assignment_created');
        if ($rescheduled instanceof VolunteerShift) {
            foreach ($this->reader->activeAssignments($rescheduled) as $other) {
                if ($other !== $assignment) {
                    $this->notifier->assignment($other, 'assignment_changed');
                }
            }
        }

        return $assignment;
    }

    /**
     * SEC-07 : créneau du même évènement, sur un poste que le demandeur gère lui-même.
     */
    private function shift(ShiftWish $wish, ?Uuid $id): VolunteerShift
    {
        $shift = null === $id ? null : $this->em->find(VolunteerShift::class, $id);
        if (null === $shift || $shift->event !== $wish->post->event || !$this->access->mayUsePost($shift->post, $this->session->requireUser())) {
            Violations::fail(['shiftId' => null === $id ? 'shift.required' : 'shift.unknown']);
        }
        $this->em->refresh($shift);

        return $shift;
    }
}
