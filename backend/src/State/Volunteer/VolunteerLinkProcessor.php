<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\UserDirectory;
use App\ApiResource\Common\Acknowledgement;
use App\ApiResource\Common\TokenInput;
use App\ApiResource\Volunteer\AddWishByLinkInput;
use App\ApiResource\Volunteer\UpdateVolunteerByLinkInput;
use App\ApiResource\Volunteer\VolunteeringByLink;
use App\ApiResource\Volunteer\VolunteerLinkTargetInput;
use App\Entity\Enum\DigestKind;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\SignedLink;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Security\Http\ApiProblemException;
use App\Security\SignedLink\SignedLinks;
use App\State\Event\Api;
use App\State\Proposal\ManagerDigest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * « Mon bénévolat » par lien signé, sans compte (BEN-02, SEC-17) : les mêmes gestes que par le
 * compte, sur la seule candidature du lien. Le libre-service, lui, exige un compte (BEN-06).
 *
 * @implements ProcessorInterface<mixed, VolunteeringByLink|Acknowledgement>
 */
final readonly class VolunteerLinkProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private VolunteerLinks $volunteerLinks,
        private SignedLinks $links,
        private VolunteerView $view,
        private VolunteerApplications $applications,
        private MyVolunteeringProcessor $mine,
        private VolunteerSpaceProvider $space,
        private StaffingLock $lock,
        private ManagerDigest $digest,
        private VolunteerNotifier $notifier,
        private UserDirectory $users,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): VolunteeringByLink|Acknowledgement
    {
        \assert($data instanceof TokenInput || $data instanceof UpdateVolunteerByLinkInput || $data instanceof AddWishByLinkInput || $data instanceof VolunteerLinkTargetInput);
        $id = Api::operationId($operation);
        [$link, $volunteer] = $this->volunteerLinks->resolve($data->token, match ($id) {
            'viewVolunteeringByLink' => null,
            'confirmVolunteeringByLink' => SignedLinkPurpose::Confirm,
            default => SignedLinkPurpose::Manage,
        });

        switch ($id) {
            case 'viewVolunteeringByLink':
                break;
            case 'confirmVolunteeringByLink':
                $this->confirm($link, $volunteer);
                break;
            case 'requestVolunteerDeletionByLink':
                $this->requestDeletion($volunteer);

                return new Acknowledgement(true);
            case 'updateVolunteeringByLink':
                \assert($data instanceof UpdateVolunteerByLinkInput);
                $previousName = $volunteer->name;
                $this->mine->edit($volunteer, function () use ($volunteer, $data): void {
                    $this->applications->update($volunteer, $data->name, $data->phone, $data->skills, $data->availabilities, $data->availabilityComment, $data->anywhere);
                });
                if (VolunteerStatus::Accepted === $volunteer->status && $volunteer->name !== $previousName) {
                    $this->notifier->renamed($volunteer, $previousName);
                }
                break;
            case 'addShiftWishByLink':
                \assert($data instanceof AddWishByLinkInput);
                $this->mine->edit($volunteer, function () use ($volunteer, $data): void {
                    $this->applications->addWish($volunteer, $data->wish, 'wish.');
                });
                break;
            case 'withdrawShiftWishByLink':
                \assert($data instanceof VolunteerLinkTargetInput);
                $wish = $this->em->find(ShiftWish::class, $data->targetId);
                if (null === $wish || $wish->volunteer !== $volunteer) {
                    throw Api::notFound();
                }
                $this->mine->edit($volunteer, function () use ($wish): void {
                    $this->em->refresh($wish);
                    $this->applications->withdrawWish($wish);
                });
                break;
            case 'resignShiftAssignmentByLink':
                \assert($data instanceof VolunteerLinkTargetInput);
                $assignment = $this->em->find(ShiftAssignment::class, $data->targetId);
                if (null === $assignment || $assignment->volunteer !== $volunteer) {
                    throw Api::notFound();
                }
                $this->mine->resign($assignment);
                break;
            case 'withdrawVolunteeringByLink':
                $this->mine->withdraw($volunteer);
                break;
            default:
                throw new \LogicException('Opération inattendue.');
        }

        return $this->view->byLink($volunteer, $link->purpose);
    }

    /**
     * BEN-02 : la candidature entre dans la file des gestionnaires. Si un compte **vérifié** a la
     * même adresse, elle lui est rattachée aussitôt (CPT-08) : suivre le lien prouve l'adresse.
     */
    private function confirm(SignedLink $link, Volunteer $volunteer): void
    {
        $event = $volunteer->event;
        if (!$this->space->applicationsOpen($event)) {
            throw self::closed();
        }
        Api::transaction($this->em, function () use ($link, $volunteer, $event): void {
            $this->lock->acquire($event, $volunteer, $link);
            if (VolunteerStatus::PendingConfirmation !== $volunteer->status || !$this->links->isUsable($link)) {
                throw VolunteerApplications::invalidState($volunteer);
            }
            $volunteer->status = VolunteerStatus::Pending;
            $volunteer->confirmBefore = null;
            $link->usedAt = $this->clock->now();
            $account = null === $volunteer->emailCanonical ? null : $this->users->findByEmail($volunteer->emailCanonical);
            if ($account instanceof User && $account->isActive()) {
                $this->applications->attach($volunteer, $account);
            }
            $this->digest->add($event, DigestKind::NewVolunteer, $volunteer->id);
        });
        $this->notifier->application($volunteer, 'application_received');
    }

    public static function closed(): ApiProblemException
    {
        return ApiProblemException::conflict('applications_closed', 'Les candidatures bénévoles sont fermées.');
    }

    /** BENO-08 : signalée aux gestionnaires, qui suppriment la fiche ; accepté en tout état (Q-b21). */
    private function requestDeletion(Volunteer $volunteer): void
    {
        if (null !== $volunteer->deletionRequestedAt) {
            return;
        }
        $volunteer->deletionRequestedAt = $this->clock->now();
        $this->em->flush();
        $this->notifier->deletionRequested($volunteer);
    }
}
