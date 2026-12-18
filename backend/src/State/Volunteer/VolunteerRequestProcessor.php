<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\MessageInput;
use App\ApiResource\Volunteer\FulfilVolunteerRequestInput;
use App\ApiResource\Volunteer\MyVolunteerRequest;
use App\ApiResource\Volunteer\RequestVolunteersInput;
use App\ApiResource\Volunteer\VolunteerRequestForManager;
use App\Entity\Enum\DigestKind;
use App\Entity\Enum\RequestStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Session;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerRequest;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Common\SubjectProvider;
use App\State\Event\Api;
use App\State\Proposal\ManagerDigest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Demandes de bénévoles d'un animateur (PROP-11) et leur traitement par un gestionnaire (BENO-11).
 * L'animateur n'affecte jamais personne.
 *
 * @implements ProcessorInterface<mixed, MyVolunteerRequest|VolunteerRequestForManager>
 */
final readonly class VolunteerRequestProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerView $view,
        private VolunteerShiftProcessor $shifts,
        private StaffingLock $lock,
        private ManagerDigest $digest,
        private VolunteerNotifier $notifier,
        private CurrentSession $session,
        private ClockInterface $clock,
    ) {
    }

    /** Demandes ouvertes au plus par séance (SECURITY, annexe A). */
    private const int MAX_OPEN = 5;

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MyVolunteerRequest|VolunteerRequestForManager
    {
        if ($data instanceof RequestVolunteersInput) {
            return $this->view->myRequest($this->open($this->subjects->require(Session::class, $uriVariables), $data));
        }

        $request = $this->subjects->require(VolunteerRequest::class, $uriVariables);
        if ($data instanceof FulfilVolunteerRequestInput) {
            $this->fulfil($request, $data);
        } else {
            \assert($data instanceof MessageInput);
            Api::transaction($this->em, function () use ($request, $data): void {
                $this->lock->acquire($request->session->event, $request);
                $this->settle($request, RequestStatus::Declined);
                $request->decisionMessage = VolunteerApplications::text($data->message);
            });
        }
        $this->notifier->requestDecided($request, RequestStatus::Accepted === $request->status);

        return $this->view->request($request);
    }

    private function open(Session $session, RequestVolunteersInput $input): VolunteerRequest
    {
        if (SessionStatus::Planned !== $session->status || $session->endsAt <= $this->clock->now()) {
            throw ApiProblemException::conflict('invalid_state', 'La séance est annulée ou terminée.', ['sessionStatus' => $session->status->value]);
        }

        return Api::transaction($this->em, function () use ($session, $input): VolunteerRequest {
            $this->lock->acquire($session->event);
            if ($this->em->getRepository(VolunteerRequest::class)->count(['session' => $session, 'status' => RequestStatus::Open]) >= self::MAX_OPEN) {
                throw ApiProblemException::conflict('request_limit', 'Cette séance a déjà 5 demandes ouvertes.', ['limit' => self::MAX_OPEN]);
            }
            $request = new VolunteerRequest($session, $input->count, $this->clock->now());
            $request->requestedBy = $this->session->requireUser();
            $request->instructions = VolunteerApplications::text($input->instructions);
            $this->em->persist($request);
            $this->digest->add($session->event, DigestKind::VolunteerRequest, $request->id);

            return $request;
        });
    }

    private function fulfil(VolunteerRequest $request, FulfilVolunteerRequestInput $input): void
    {
        $event = $request->session->event;
        $post = $this->em->find(VolunteerPost::class, $input->postId);
        if (null === $post || $post->event !== $event) {
            Violations::fail(['postId' => 'post.unknown']);
        }
        Api::transaction($this->em, function () use ($request, $input, $post, $event): void {
            $this->lock->acquire($event, $request);
            $this->settle($request, RequestStatus::Accepted);
            $request->shift = $this->shifts->create($post, $input->startsAt, $input->endsAt, $input->minVolunteers, $input->maxVolunteers, $input->selfService, $request->session);
        });
    }

    private function settle(VolunteerRequest $request, RequestStatus $status): void
    {
        if (RequestStatus::Open !== $request->status) {
            throw ApiProblemException::conflict('invalid_state', 'Cette demande a déjà été traitée.', ['status' => $request->status->value]);
        }
        $request->status = $status;
        $request->decidedBy = $this->session->requireUser();
        $request->decidedAt = $this->clock->now();
    }
}
