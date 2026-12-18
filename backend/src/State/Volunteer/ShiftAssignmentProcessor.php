<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Volunteer\AssignVolunteerInput;
use App\ApiResource\Volunteer\SessionVolunteerForHost;
use App\ApiResource\Volunteer\ShiftAssignmentView;
use App\ApiResource\Volunteer\ShiftCheckInput;
use App\Domain\Volunteer\AssignmentTransitions;
use App\Domain\Volunteer\Period;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\ShiftAssignment;
use App\Entity\Volunteer;
use App\Entity\VolunteerShift;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Affectations et pointage (BENO-07, BENO-10, PROP-11). Le pointage de l'animateur est marqué
 * « déclaré par l'animateur » et n'est accepté qu'à ± 2 h du créneau.
 *
 * @implements ProcessorInterface<mixed, ShiftAssignmentView|SessionVolunteerForHost>
 */
final readonly class ShiftAssignmentProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerAccess $access,
        private VolunteerView $view,
        private ShiftAssigner $assigner,
        private StaffingLock $lock,
        private VolunteerNotifier $notifier,
        private CurrentSession $session,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ShiftAssignmentView|SessionVolunteerForHost
    {
        $id = Api::operationId($operation);
        if ('assignVolunteer' === $id) {
            \assert($data instanceof AssignVolunteerInput);

            return $this->view->assignment($this->assign($this->subjects->require(VolunteerShift::class, $uriVariables), $data));
        }

        $assignment = $this->subjects->require(ShiftAssignment::class, $uriVariables);
        switch ($id) {
            case 'removeShiftAssignment':
                \assert($data instanceof VersionInput);
                Versions::check($assignment, $data->version);
                $this->change($assignment, function () use ($assignment): void {
                    $this->assigner->end($assignment, AssignmentStatus::Removed);
                }, $data->version);
                $this->notifier->assignment($assignment, 'assignment_removed');
                break;
            case 'checkInShiftAssignment':
                \assert($data instanceof ShiftCheckInput);
                $this->change($assignment, fn () => $this->checkIn($assignment, $data->at));
                break;
            case 'checkOutShiftAssignment':
                \assert($data instanceof ShiftCheckInput);
                $this->change($assignment, fn () => $this->checkOut($assignment, $data->at));
                break;
            case 'markShiftAssignmentAbsent':
                $this->change($assignment, static function () use ($assignment): void {
                    self::assertState(AssignmentTransitions::canMarkAbsent($assignment->status), $assignment);
                    $assignment->status = AssignmentStatus::Absent;
                });
                break;
            case 'resetShiftAssignmentAttendance':
                $this->change($assignment, function () use ($assignment): void {
                    $this->reset($assignment);
                });
                break;
            case 'hostCheckInShiftAssignment':
            case 'hostCheckOutShiftAssignment':
                $this->assertHostWindow($assignment);
                $this->change($assignment, function () use ($assignment, $id): void {
                    'hostCheckInShiftAssignment' === $id ? $this->checkIn($assignment, null) : $this->checkOut($assignment, null);
                    $assignment->hostDeclared = $assignment->hostDeclared || !$this->access->mayUsePost($assignment->shift->post, $this->session->requireUser());
                });

                return $this->view->forHost($assignment);
            default:
                throw new \LogicException('Opération inattendue.');
        }

        return $this->view->assignment($assignment);
    }

    private function assign(VolunteerShift $shift, AssignVolunteerInput $input): ShiftAssignment
    {
        $volunteer = $this->em->find(Volunteer::class, $input->volunteerId);
        if (null === $volunteer || $volunteer->event !== $shift->event) {
            // SEC-07 : une fiche d'un autre évènement n'existe pas pour ce demandeur.
            Violations::fail(['volunteerId' => 'volunteer.unknown']);
        }
        $assignment = Api::transaction($this->em, function () use ($shift, $volunteer, $input): ShiftAssignment {
            $this->lock->acquire($shift->event, $shift, $volunteer);
            if (VolunteerStatus::Accepted !== $volunteer->status && !$this->access->canManage($shift->event, $this->session->requireUser())) {
                // BENO-09 : un responsable ne voit que les bénévoles acceptés ; les autres fiches n'existent pas pour lui.
                Violations::fail(['volunteerId' => 'volunteer.unknown']);
            }

            return $this->assigner->assign($shift, $volunteer, $this->session->requireUser(), $input->forceAvailability);
        });
        $this->notifier->assignment($assignment, 'assignment_created');

        return $assignment;
    }

    /**
     * @param callable(): mixed $work
     */
    private function change(ShiftAssignment $assignment, callable $work, ?int $version = null): void
    {
        Api::transaction($this->em, function () use ($assignment, $work, $version): void {
            $this->lock->acquire($assignment->shift->event, $assignment);
            if (null !== $version) {
                Versions::check($assignment, $version);
            }
            $work();
        });
    }

    private function checkIn(ShiftAssignment $assignment, ?\DateTimeImmutable $at): void
    {
        self::assertState(AssignmentTransitions::canCheckIn($assignment->status), $assignment);
        $assignment->status = AssignmentStatus::Present;
        $assignment->arrivedAt = $at ?? $this->clock->now();
    }

    private function checkOut(ShiftAssignment $assignment, ?\DateTimeImmutable $at): void
    {
        self::assertState(AssignmentTransitions::canCheckOut($assignment->status), $assignment);
        $leftAt = $at ?? $this->clock->now();
        if (null !== $assignment->arrivedAt && $leftAt < $assignment->arrivedAt) {
            Violations::fail(['at' => 'range.invalid']);
        }
        $assignment->status = AssignmentStatus::Done;
        $assignment->leftAt = $leftAt;
    }

    /** Correction d'un pointage ou d'une absence, y compris déclaré par l'animateur (BENO-10). */
    private function reset(ShiftAssignment $assignment): void
    {
        self::assertState(AssignmentTransitions::canReset($assignment->status), $assignment);
        if (AssignmentStatus::Absent === $assignment->status) {
            // Absente, la personne ne comptait plus : elle ou sa place ont pu être prises depuis.
            $this->assigner->assertStillFits($assignment);
        }
        $assignment->status = AssignmentStatus::Assigned;
        $assignment->arrivedAt = null;
        $assignment->leftAt = null;
        $assignment->hostDeclared = false;
    }

    private static function assertState(bool $allowed, ShiftAssignment $assignment): void
    {
        if (!$allowed) {
            throw ApiProblemException::conflict('invalid_state', 'L\'état de l\'affectation ne permet pas cette action.', ['status' => $assignment->status->value]);
        }
    }

    /** PROP-11 : la fenêtre vaut pour quiconque passe par cette route (Q-b14). */
    private function assertHostWindow(ShiftAssignment $assignment): void
    {
        $shift = $assignment->shift;
        if (!Period::inHostWindow($shift->startsAt, $shift->endsAt, $this->clock->now())) {
            [$opensAt, $closesAt] = Period::hostWindow($shift->startsAt, $shift->endsAt);

            throw ApiProblemException::conflict('outside_check_window', 'Le pointage par l\'animateur est possible de 2 h avant à 2 h après le créneau.', ['opensAt' => VolunteerView::local($opensAt, $shift->event)->format(\DATE_ATOM), 'closesAt' => VolunteerView::local($closesAt, $shift->event)->format(\DATE_ATOM)]);
        }
    }
}
