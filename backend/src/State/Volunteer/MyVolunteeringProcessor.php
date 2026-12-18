<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\TokenInput;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Volunteer\MyAssignment;
use App\ApiResource\Volunteer\MyVolunteering;
use App\ApiResource\Volunteer\SelfAssignInput;
use App\ApiResource\Volunteer\ShiftWishInput;
use App\ApiResource\Volunteer\UpdateMyVolunteeringInput;
use App\Domain\Volunteer\Audit\Ref\Event as EventRef;
use App\Domain\Volunteer\Audit\Ref\Volunteer as VolunteerRef;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\Volunteer;
use App\Entity\VolunteerShift;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * « Mon bénévolat », par son compte (BEN-05 à BEN-08) : coordonnées, souhaits, libre-service,
 * désistement, retrait ; et rattachement d'une fiche par son lien (BENO-08, SEC-22).
 *
 * @implements ProcessorInterface<mixed, MyVolunteering|MyAssignment>
 */
final readonly class MyVolunteeringProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerView $view,
        private VolunteerApplications $applications,
        private VolunteerLinks $links,
        private ShiftAssigner $assigner,
        private StaffingLock $lock,
        private VolunteerNotifier $notifier,
        private CurrentSession $session,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MyVolunteering|MyAssignment
    {
        switch (Api::operationId($operation)) {
            case 'resignMyShiftAssignment':
                $assignment = $this->subjects->require(ShiftAssignment::class, $uriVariables);
                $this->resign($assignment);

                return $this->view->myAssignment($assignment);
            case 'attachVolunteeringByLink':
                \assert($data instanceof TokenInput);
                $volunteer = $this->attach($data->token);
                break;
            case 'withdrawMyShiftWish':
                $wish = $this->subjects->require(ShiftWish::class, $uriVariables);
                $volunteer = $wish->volunteer;
                $this->edit($volunteer, function () use ($wish): void {
                    $this->em->refresh($wish);
                    $this->applications->withdrawWish($wish);
                });
                break;
            case 'updateMyVolunteering':
                \assert($data instanceof UpdateMyVolunteeringInput);
                $volunteer = $this->subjects->require(Volunteer::class, $uriVariables);
                $this->update($volunteer, $data);
                break;
            case 'addMyShiftWish':
                \assert($data instanceof ShiftWishInput);
                $volunteer = $this->subjects->require(Volunteer::class, $uriVariables);
                $this->edit($volunteer, function () use ($volunteer, $data): void {
                    $this->applications->addWish($volunteer, $data);
                });
                break;
            case 'selfAssignToShift':
                \assert($data instanceof SelfAssignInput);
                $volunteer = $this->subjects->require(Volunteer::class, $uriVariables);
                $this->selfAssign($volunteer, $data);
                break;
            case 'withdrawMyVolunteering':
                \assert($data instanceof VersionInput);
                $volunteer = $this->subjects->require(Volunteer::class, $uriVariables);
                $this->withdraw($volunteer, $data->version);
                break;
            default:
                throw new \LogicException('Opération inattendue.');
        }

        return $this->view->mine([$volunteer])[0];
    }

    /**
     * Désistement d'une affectation ; à moins de 24 h du créneau, les gestionnaires sont prévenus
     * tout de suite (NOTIF-06). Aussi appelé pour le lien de gestion.
     */
    public function resign(ShiftAssignment $assignment): void
    {
        $this->applications->assertEditable($assignment->volunteer);
        Api::transaction($this->em, function () use ($assignment): void {
            $this->lock->acquire($assignment->shift->event, $assignment);
            $this->applications->resign($assignment);
        });
        if ($this->notifier->isUrgent($assignment)) {
            $this->notifier->urgentResignation($assignment);
        }
    }

    public function withdraw(Volunteer $volunteer, ?int $version = null): void
    {
        $this->applications->assertEditable($volunteer);
        $resigned = Api::transaction($this->em, function () use ($volunteer, $version): array {
            $this->lock->acquire($volunteer->event, $volunteer);
            if (null !== $version) {
                Versions::check($volunteer, $version);
            }

            return $this->applications->withdraw($volunteer);
        });
        foreach ($resigned as $assignment) {
            if ($this->notifier->isUrgent($assignment)) {
                $this->notifier->urgentResignation($assignment);
            }
        }
    }

    /**
     * Écriture de la personne sur sa candidature : contrôlée, puis refaite sous verrou.
     *
     * @param callable(): void $work
     */
    public function edit(Volunteer $volunteer, callable $work): void
    {
        $this->applications->assertEditable($volunteer);
        Api::transaction($this->em, function () use ($volunteer, $work): void {
            $this->lock->acquire($volunteer->event, $volunteer);
            $this->applications->assertEditable($volunteer);
            $work();
        });
    }

    private function update(Volunteer $volunteer, UpdateMyVolunteeringInput $input): void
    {
        $previousName = $volunteer->name;
        $this->edit($volunteer, function () use ($volunteer, $input): void {
            Versions::check($volunteer, $input->version);
            $this->applications->update($volunteer, $input->name, $input->phone, $input->skills, $input->availabilities, $input->availabilityComment, $input->anywhere);
        });
        if (VolunteerStatus::Accepted === $volunteer->status && $volunteer->name !== $previousName) {
            $this->notifier->renamed($volunteer, $previousName);
        }
    }

    /**
     * BEN-06 : mêmes contrôles qu'une affectation, aucun forçable. Un créneau qui n'est pas ouvert au
     * libre-service, d'un autre évènement ou déjà terminé donne la même erreur qu'un créneau inconnu.
     */
    private function selfAssign(Volunteer $volunteer, SelfAssignInput $input): void
    {
        $this->applications->assertEventAvailable($volunteer->event);
        Api::transaction($this->em, function () use ($volunteer, $input): void {
            $this->lock->acquire($volunteer->event, $volunteer);
            if (VolunteerStatus::Accepted !== $volunteer->status) {
                throw ApiProblemException::conflict('volunteer_not_accepted', 'Votre candidature n\'est pas acceptée.', ['volunteerStatus' => $volunteer->status->value]);
            }
            $shift = $this->em->find(VolunteerShift::class, $input->shiftId);
            if (null !== $shift) {
                $this->em->refresh($shift);
            }
            if (null === $shift || $shift->event !== $volunteer->event || !$shift->selfService || $shift->endsAt <= $this->clock->now()) {
                Violations::fail(['shiftId' => 'shift.unknown']);
            }
            $this->assigner->assign($shift, $volunteer, $volunteer->user, selfService: true);
        });
    }

    /**
     * Le provider a déjà vérifié le lien et l'adresse ; ils le sont à nouveau, sous verrou.
     */
    private function attach(#[\SensitiveParameter] string $token): Volunteer
    {
        $user = $this->session->requireUser();
        [, $volunteer] = $this->links->resolve($token);
        VolunteerSpaceProvider::assertAddressedTo($volunteer, $user);
        $this->applications->assertEventAvailable($volunteer->event);
        Api::transaction($this->em, function () use ($volunteer, $user): void {
            $this->lock->acquire($volunteer->event, $volunteer);
            $this->applications->attach($volunteer, $user);
            $this->audit->log('volunteer.sheet.attached', new VolunteerRef($volunteer->id), [], new EventRef($volunteer->event->id));
        });

        return $volunteer;
    }
}
