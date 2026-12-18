<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\TimeRange;
use App\ApiResource\Volunteer\DuplicateVolunteerShiftInput;
use App\ApiResource\Volunteer\UpdateVolunteerShiftInput;
use App\ApiResource\Volunteer\VolunteerShiftBatch;
use App\ApiResource\Volunteer\VolunteerShiftBatchInput;
use App\ApiResource\Volunteer\VolunteerShiftFromSessionInput;
use App\ApiResource\Volunteer\VolunteerShiftInput;
use App\ApiResource\Volunteer\VolunteerShiftView;
use App\Domain\Schedule\SlotSeries;
use App\Domain\Venue\Blockers;
use App\Domain\Volunteer\Period;
use App\Entity\Enum\SessionStatus;
use App\Entity\Enum\WishStatus;
use App\Entity\Event;
use App\Entity\Session;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Créneaux bénévoles (BENO-02, BENO-03, BENO-R2, BENO-R3) : horaires libres, même hors des dates de
 * l'évènement ; le lien vers une séance est indicatif. Ce qui touche à l'effectif ou à l'horaire se
 * décide sous `StaffingLock`.
 *
 * @implements ProcessorInterface<mixed, VolunteerShiftView|VolunteerShiftBatch|null>
 */
final readonly class VolunteerShiftProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerAccess $access,
        private VolunteerReader $reader,
        private VolunteerView $view,
        private ShiftAssigner $assigner,
        private StaffingLock $lock,
        private VolunteerNotifier $notifier,
        private CurrentSession $session,
        private ClockInterface $clock,
    ) {
    }

    /** Créneaux créés au plus en une fois. */
    private const int BATCH_LIMIT = 200;

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): VolunteerShiftView|VolunteerShiftBatch|null
    {
        switch (Api::operationId($operation)) {
            case 'createVolunteerShift':
                \assert($data instanceof VolunteerShiftInput);
                $post = $this->subjects->require(VolunteerPost::class, $uriVariables);
                $shift = $this->create($post, $data->startsAt, $data->endsAt, $data->minVolunteers, $data->maxVolunteers, $data->selfService, $this->linkedSession($post->event, $data->sessionId));
                break;
            case 'createVolunteerShiftFromSession':
                \assert($data instanceof VolunteerShiftFromSessionInput);
                $post = $this->subjects->require(VolunteerPost::class, $uriVariables);
                $session = $this->linkedSession($post->event, $data->sessionId);
                \assert(null !== $session);
                $shift = $this->create($post, $session->startsAt->modify(\sprintf('-%d minutes', $data->minutesBefore)), $session->endsAt->modify(\sprintf('+%d minutes', $data->minutesAfter)), $data->minVolunteers, $data->maxVolunteers, $data->selfService, $session);
                break;
            case 'createVolunteerShiftBatch':
                \assert($data instanceof VolunteerShiftBatchInput);

                return $this->batch($this->subjects->require(VolunteerPost::class, $uriVariables), $data, Api::flag($context, 'dryRun'));
            case 'updateVolunteerShift':
                \assert($data instanceof UpdateVolunteerShiftInput);
                $shift = $this->subjects->require(VolunteerShift::class, $uriVariables);
                $this->update($shift, $data);
                break;
            case 'duplicateVolunteerShift':
                \assert($data instanceof DuplicateVolunteerShiftInput);
                $source = $this->subjects->require(VolunteerShift::class, $uriVariables);
                $shift = $this->create($this->targetPost($source, $data->postId), $data->startsAt, $data->endsAt, $source->minVolunteers, $source->maxVolunteers, $source->selfService, $source->session);
                break;
            case 'deleteVolunteerShift':
                $this->delete($this->subjects->require(VolunteerShift::class, $uriVariables));

                return null;
            default:
                throw new \LogicException('Opération inattendue.');
        }

        return $this->view->shifts([$shift])[0];
    }

    /**
     * Crée un créneau après contrôle (aussi appelé pour transformer une demande d'animateur).
     */
    public function create(VolunteerPost $post, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, int $minimum, ?int $maximum, bool $selfService, ?Session $session): VolunteerShift
    {
        self::assertRange($startsAt, $endsAt);
        self::assertCapacity($minimum, $maximum);
        $shift = new VolunteerShift($post, $post->event, $startsAt, $endsAt);
        $shift->minVolunteers = $minimum;
        $shift->maxVolunteers = $maximum;
        $shift->selfService = $selfService;
        $shift->session = $session;
        $this->em->persist($shift);
        $this->em->flush();

        return $shift;
    }

    /** Lecture d'une plage : 422 sur `endsAt`. */
    public static function assertRange(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): void
    {
        $code = Period::violation($startsAt, $endsAt);
        if (null !== $code) {
            Violations::fail(['endsAt' => $code]);
        }
    }

    private static function assertCapacity(int $minimum, ?int $maximum): void
    {
        if (null !== $maximum && $maximum < $minimum) {
            Violations::fail(['maxVolunteers' => 'capacity.invalid']);
        }
    }

    /**
     * SEC-07 : séance de **cet** évènement, non annulée.
     */
    private function linkedSession(Event $event, ?Uuid $id): ?Session
    {
        if (null === $id) {
            return null;
        }
        $session = $this->em->find(Session::class, $id);
        if (null === $session || $session->event !== $event || SessionStatus::Planned !== $session->status) {
            Violations::fail(['sessionId' => 'session.unknown']);
        }

        return $session;
    }

    /**
     * SEC-07 : poste du même évènement, que le demandeur peut lui-même gérer. Inconnu, d'un autre
     * évènement ou d'une autre équipe : même erreur.
     */
    private function targetPost(VolunteerShift $shift, ?Uuid $id): VolunteerPost
    {
        if (null === $id || $id->equals($shift->post->id)) {
            return $shift->post;
        }
        $post = $this->em->find(VolunteerPost::class, $id);
        if (null === $post || $post->event !== $shift->event || !$this->access->mayUsePost($post, $this->session->requireUser())) {
            Violations::fail(['postId' => 'post.unknown']);
        }

        return $post;
    }

    private function batch(VolunteerPost $post, VolunteerShiftBatchInput $input, bool $dryRun): VolunteerShiftBatch
    {
        self::assertCapacity($input->minVolunteers, $input->maxVolunteers);
        try {
            $periods = SlotSeries::plan(array_values(array_unique($input->days)), $input->dayStart, $input->dayEnd, $input->durationMinutes, $input->breakMinutes, $post->event->timezone);
        } catch (\DomainException $error) {
            Violations::fail([SlotSeries::NONEXISTENT_TIME === $error->getMessage() ? 'dayStart' : 'dayEnd' => $error->getMessage()]);
        }
        if ([] === $periods) {
            Violations::fail(['durationMinutes' => 'batch.empty']);
        }
        if (\count($periods) > self::BATCH_LIMIT) {
            Violations::fail(['days' => 'batch.too_many']);
        }
        if (!$dryRun) {
            Api::transaction($this->em, function () use ($post, $input, $periods): void {
                foreach ($periods as [$startsAt, $endsAt]) {
                    $this->create($post, $startsAt, $endsAt, $input->minVolunteers, $input->maxVolunteers, $input->selfService, null);
                }
            });
        }

        return new VolunteerShiftBatch(!$dryRun, array_map(static fn (array $period): TimeRange => new TimeRange(VolunteerView::local($period[0], $post->event), VolunteerView::local($period[1], $post->event)), $periods));
    }

    /**
     * Nouvel horaire : refusé s'il chevauche une autre affectation d'un bénévole du créneau ;
     * nouveau maximum : refusé sous l'effectif déjà affecté. Les bénévoles attendus sont prévenus si
     * l'horaire ou le poste change (NOTIF-05).
     */
    private function update(VolunteerShift $shift, UpdateVolunteerShiftInput $input): void
    {
        Versions::check($shift, $input->version);
        self::assertRange($input->startsAt, $input->endsAt);
        $post = $this->targetPost($shift, $input->postId);
        // Un lien vers une séance annulée depuis reste tel quel ; il ne se choisit plus.
        $session = null !== $input->sessionId && true === $shift->session?->id->equals($input->sessionId) ? $shift->session : $this->linkedSession($shift->event, $input->sessionId);

        $moved = Api::transaction($this->em, function () use ($shift, $input, $post, $session): bool {
            $this->lock->acquire($shift->event, $shift);
            Versions::check($shift, $input->version);
            $filled = $this->reader->filled([$shift])[$shift->id->toRfc4122()] ?? 0;
            if (null !== $input->maxVolunteers && $input->maxVolunteers < $filled) {
                throw ApiProblemException::conflict('capacity_below_assigned', 'Le maximum est inférieur au nombre de bénévoles déjà affectés.', ['filled' => $filled]);
            }
            $moved = $this->assigner->reschedule($shift, $input->startsAt, $input->endsAt) || $shift->post !== $post;
            $shift->post = $post;
            $shift->minVolunteers = $input->minVolunteers;
            $shift->maxVolunteers = $input->maxVolunteers;
            $shift->selfService = $input->selfService;
            $shift->session = $session;

            return $moved;
        });

        if ($moved) {
            foreach ($this->reader->activeAssignments($shift) as $assignment) {
                $this->notifier->assignment($assignment, 'assignment_changed');
            }
        }
    }

    /**
     * RT-03 : bloqué par une affectation active. Sinon les souhaits en cours sur ce créneau sont
     * déclinés (BENO-R5) et les affectations closes partent avec lui.
     */
    private function delete(VolunteerShift $shift): void
    {
        $declined = Api::transaction($this->em, function () use ($shift): array {
            $this->lock->acquire($shift->event, $shift);
            $blockers = new Blockers();
            foreach ($this->reader->activeAssignments($shift) as $assignment) {
                $blockers->add('shift_assignment', 'shift_assignment', $assignment->id->toRfc4122(), $assignment->volunteer->name);
            }
            if (!$blockers->isEmpty()) {
                throw $blockers->conflict('has_dependents', 'Des bénévoles sont affectés à ce créneau : retirez-les d\'abord.');
            }
            $declined = [];
            foreach ($this->em->getRepository(ShiftWish::class)->findBy(['shift' => $shift]) as $wish) {
                if (WishStatus::Pending === $wish->status || WishStatus::Accepted === $wish->status) {
                    $wish->status = WishStatus::Declined;
                    $wish->decidedAt = $this->clock->now();
                    $declined[] = $wish;
                }
                $wish->shift = null;
            }
            foreach ($this->em->getRepository(ShiftAssignment::class)->findBy(['shift' => $shift]) as $assignment) {
                $this->em->remove($assignment);
            }
            $this->em->flush();
            $this->em->remove($shift);

            return $declined;
        });

        foreach ($declined as $wish) {
            $this->notifier->wishDeclined($wish, null);
        }
    }
}
