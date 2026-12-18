<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Email\EmailCanonicalizer;
use App\ApiResource\Common\MessageVersionInput;
use App\ApiResource\Volunteer\AddVolunteerManuallyInput;
use App\ApiResource\Volunteer\UpdateVolunteerInput;
use App\ApiResource\Volunteer\VolunteerDecisionInput;
use App\ApiResource\Volunteer\VolunteerForManager;
use App\Domain\Venue\Blockers;
use App\Domain\Volunteer\ApplicationTransitions;
use App\Domain\Volunteer\AssignmentTransitions;
use App\Domain\Volunteer\Audit\Ref\Event as EventRef;
use App\Domain\Volunteer\Audit\Ref\Volunteer as VolunteerRef;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\Security\SignedLink\SignedLinks;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Fiches bénévoles côté gestionnaire (BENO-05, BENO-08, BENO-09) : ajout à la main, correction,
 * décision, suppression.
 *
 * @implements ProcessorInterface<mixed, VolunteerForManager|null>
 */
final readonly class VolunteerSheetProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerView $view,
        private VolunteerReader $reader,
        private VolunteerApplications $applications,
        private ShiftAssigner $assigner,
        private StaffingLock $lock,
        private VolunteerNotifier $notifier,
        private SignedLinks $links,
        private CurrentSession $session,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?VolunteerForManager
    {
        $id = Api::operationId($operation);
        $viewer = $this->session->requireUser();
        if ('addVolunteerManually' === $id) {
            \assert($data instanceof AddVolunteerManuallyInput);

            return $this->view->forManager([$this->add($this->subjects->require(Event::class, $uriVariables), $data, $viewer)], $viewer)[0];
        }

        $volunteer = $this->subjects->require(Volunteer::class, $uriVariables);
        switch ($id) {
            case 'updateVolunteer':
                \assert($data instanceof UpdateVolunteerInput);
                $this->update($volunteer, $data, $viewer);
                break;
            case 'acceptVolunteer':
                \assert($data instanceof MessageVersionInput);
                $this->accept($volunteer, $data->version, VolunteerApplications::text($data->message));
                break;
            case 'declineVolunteer':
                \assert($data instanceof VolunteerDecisionInput);
                $this->decide($volunteer, $data, VolunteerStatus::Declined);
                break;
            case 'resetVolunteer':
                \assert($data instanceof VolunteerDecisionInput);
                $this->decide($volunteer, $data, VolunteerStatus::Pending);
                break;
            case 'deleteVolunteer':
                $this->delete($volunteer);

                return null;
            default:
                throw new \LogicException('Opération inattendue.');
        }

        return $this->view->forManager([$volunteer], $viewer)[0];
    }

    /**
     * BENO-08, SEC-22 : l'adresse saisie ne rattache rien, ne révèle rien et n'occupe pas l'unicité ;
     * la réponse est la même que l'adresse ait ou non un compte. La personne est prévenue par un
     * lien pour rattacher la fiche à son compte ou en demander la suppression (NOTIF-09).
     */
    private function add(Event $event, AddVolunteerManuallyInput $input, User $by): Volunteer
    {
        $email = self::email($input->email);
        $volunteer = new Volunteer($event, trim($input->name), VolunteerStatus::Accepted, VolunteerOrigin::Manager, $by->getLocale(), $this->clock->now());
        $volunteer->emailCanonical = $email;
        $volunteer->phone = VolunteerApplications::text($input->phone);
        $volunteer->skills = VolunteerApplications::text($input->skills);
        $volunteer->decidedAt = $this->clock->now();
        Api::transaction($this->em, function () use ($volunteer): void {
            $this->em->persist($volunteer);
        });
        if (null !== $email) {
            $this->notifier->manualSheet($volunteer);
        }

        return $volunteer;
    }

    private function update(Volunteer $volunteer, UpdateVolunteerInput $input, User $viewer): void
    {
        $email = self::email($input->email);
        $own = VolunteerView::isOwn($volunteer, $viewer);
        if ($own && null !== $input->internalNotes) {
            // Q-b12 : on ne lit ni n'écrit les notes internes de sa propre fiche.
            Violations::fail(['internalNotes' => 'internal_notes.own_sheet']);
        }
        if (null !== $volunteer->user) {
            // L'adresse d'une fiche rattachée est celle du compte : elle ne se corrige que dans le profil.
            if (null !== $email && $email !== $volunteer->user->getEmail()) {
                Violations::fail(['email' => 'email.account_managed']);
            }
            $email = $volunteer->emailCanonical;
        }
        $changed = $email !== $volunteer->emailCanonical;

        Versions::guarded($this->em, $volunteer, $input->version, function () use ($volunteer, $input, $email, $own, $changed): void {
            $volunteer->name = trim($input->name);
            $volunteer->phone = VolunteerApplications::text($input->phone);
            $volunteer->skills = VolunteerApplications::text($input->skills);
            if (!$own) {
                $volunteer->internalNotes = VolunteerApplications::text($input->internalNotes);
            }
            if ($changed) {
                // La nouvelle adresse n'est plus celle que la personne a prouvée : la fiche suit désormais
                // les règles d'une fiche saisie par un gestionnaire (jamais rattachée d'office, SEC-22) et
                // les liens envoyés à l'ancienne adresse ne valent plus rien (SEC-17).
                $volunteer->emailCanonical = $email;
                $volunteer->origin = VolunteerOrigin::Manager;
                $this->links->revoke($volunteer, null, false);
            }
        });
        if ($changed && null !== $email && ApplicationTransitions::isActive($volunteer->status)) {
            $this->notifier->manualSheet($volunteer);
        }
    }

    private function accept(Volunteer $volunteer, int $version, ?string $message): void
    {
        Versions::check($volunteer, $version);
        Api::transaction($this->em, function () use ($volunteer, $version, $message): void {
            $this->lock->acquire($volunteer->event, $volunteer);
            Versions::check($volunteer, $version);
            if (!ApplicationTransitions::canAccept($volunteer->status)) {
                throw VolunteerApplications::invalidState($volunteer);
            }
            $this->settle($volunteer, VolunteerStatus::Accepted, $message);
        });
        // Sans compte, l'e-mail ne porte aucun texte libre (SEC-29) : le message se lit par le lien de gestion.
        $this->notifier->application($volunteer, null !== $message && null !== $volunteer->user ? 'application_accepted_message' : 'application_accepted', $message);
    }

    /**
     * BENO-05 : refuser ou remettre en attente une candidature acceptée retire ses affectations non
     * pointées, après confirmation. Leurs souhaits redeviennent `à traiter` (BENO-R5).
     */
    private function decide(Volunteer $volunteer, VolunteerDecisionInput $input, VolunteerStatus $to): void
    {
        Versions::check($volunteer, $input->version);
        Api::transaction($this->em, function () use ($volunteer, $input, $to): void {
            $this->lock->acquire($volunteer->event, $volunteer);
            Versions::check($volunteer, $input->version);
            $allowed = VolunteerStatus::Declined === $to ? ApplicationTransitions::canDecline($volunteer->status) : ApplicationTransitions::canReset($volunteer->status);
            if (!$allowed) {
                throw VolunteerApplications::invalidState($volunteer);
            }
            if (VolunteerStatus::Pending === $to && VolunteerStatus::Declined === $volunteer->status) {
                $this->assertNoOther($volunteer);
            }
            $assignments = $this->assigner->notCheckedIn($volunteer);
            if ([] !== $assignments && !$input->confirm) {
                throw ApiProblemException::conflict('confirmation_required', 'Les affectations non pointées de cette personne seront retirées : confirmez.', ['assignments' => array_map(ShiftAssigner::describe(...), $assignments)]);
            }
            foreach ($assignments as $assignment) {
                $this->assigner->end($assignment, AssignmentStatus::Removed);
            }
            $this->settle($volunteer, $to, VolunteerApplications::text($input->message));
        });
        $this->notifier->application($volunteer, VolunteerStatus::Declined === $to ? 'application_declined' : 'application_reset', $volunteer->decisionMessage);
    }

    private function settle(Volunteer $volunteer, VolunteerStatus $status, ?string $message): void
    {
        $volunteer->status = $status;
        $volunteer->decisionMessage = $message;
        $volunteer->decidedAt = $this->clock->now();
    }

    /** Une personne refusée a pu renvoyer une candidature depuis : une seule reste en cours (BEN-03). */
    private function assertNoOther(Volunteer $volunteer): void
    {
        $other = null === $volunteer->user ? null : $this->applications->activeFor($volunteer->event, $volunteer->user);
        if (null === $other && null !== $volunteer->emailCanonical && VolunteerOrigin::Public === $volunteer->origin) {
            $other = $this->em->getRepository(Volunteer::class)->findOneBy(['event' => $volunteer->event, 'emailCanonical' => $volunteer->emailCanonical, 'origin' => VolunteerOrigin::Public, 'status' => ApplicationTransitions::ACTIVE]);
        }
        if (null !== $other) {
            throw ApiProblemException::conflict('invalid_state', 'Cette personne a une autre candidature en cours.', ['status' => $volunteer->status->value, 'activeVolunteerId' => $other->id->toRfc4122()]);
        }
    }

    /**
     * RT-03 : bloquée par une affectation active ou pointée ; sinon souhaits, disponibilités, liens
     * et affectations closes partent avec la fiche.
     */
    private function delete(Volunteer $volunteer): void
    {
        Api::transaction($this->em, function () use ($volunteer): void {
            $this->lock->acquire($volunteer->event, $volunteer);
            $blockers = new Blockers();
            foreach ($this->reader->assignments([$volunteer])[$volunteer->id->toRfc4122()] ?? [] as $assignment) {
                if (AssignmentTransitions::isActive($assignment->status)) {
                    $blockers->add('shift_assignment', 'shift_assignment', $assignment->id->toRfc4122(), self::label($assignment));
                }
            }
            if (!$blockers->isEmpty()) {
                throw $blockers->conflict('has_dependents', 'Cette personne a des affectations : retirez-les d\'abord.');
            }
            $this->audit->log('volunteer.sheet.deleted', new VolunteerRef($volunteer->id), ['status' => $volunteer->status->value, 'deletionRequested' => null !== $volunteer->deletionRequestedAt], new EventRef($volunteer->event->id));
            $this->em->remove($volunteer);
        });
    }

    private static function label(ShiftAssignment $assignment): string
    {
        return \sprintf('%s — %s', $assignment->shift->post->name, VolunteerView::when($assignment->shift->startsAt, $assignment->shift->endsAt, $assignment->shift->event));
    }

    private static function email(?string $input): ?string
    {
        if (null === VolunteerApplications::text($input)) {
            return null;
        }

        return EmailCanonicalizer::tryCanonicalize((string) $input) ?? Violations::fail(['email' => 'email.invalid']);
    }
}
