<?php

declare(strict_types=1);

namespace App\State\Proposal;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\MessageInput;
use App\ApiResource\Common\ReasonInput;
use App\ApiResource\Proposal\AcceptSessionCancellationInput;
use App\ApiResource\Proposal\MySessionCancellationRequest;
use App\ApiResource\Proposal\SessionCancellationRequestForManager;
use App\ApiResource\Schedule\CancelSessionInput;
use App\Domain\Registration\Audit\HostingAudit;
use App\Entity\Enum\DigestKind;
use App\Entity\Enum\RequestStatus;
use App\Entity\Session;
use App\Entity\SessionCancellationRequest;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Session\CurrentSession;
use App\State\Activity\ActivityWriter;
use App\State\Activity\Locks;
use App\State\Event\Api;
use App\State\Schedule\SessionPlacement;
use App\State\Schedule\SessionProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Demandes d'annulation d'une séance par un animateur (PROP-13) : `ouverte` → `acceptée` (annule la
 * séance, PROG-09) ou `refusée`. Une seule demande ouverte par séance.
 *
 * @implements ProcessorInterface<mixed, MySessionCancellationRequest|SessionCancellationRequestForManager>
 */
final readonly class CancellationRequestProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ProposalView $view,
        private Locks $locks,
        private SessionPlacement $placement,
        private SessionProcessor $sessions,
        private ManagerDigest $digest,
        private HostMailer $mailer,
        private CurrentSession $session,
        private HostingAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MySessionCancellationRequest|SessionCancellationRequestForManager
    {
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();
        $user = $this->session->requireUser();
        if ($data instanceof ReasonInput) {
            return $this->view->myCancellation(Api::transaction($this->em, fn (): SessionCancellationRequest => $this->request($this->em->find(Session::class, $uuid) ?? throw Api::notFound(), $data, $user)));
        }

        $accept = $data instanceof AcceptSessionCancellationInput ? $data : null;
        $message = ActivityWriter::text($accept->message ?? ($data instanceof MessageInput ? $data->message : null));
        $request = Api::transaction($this->em, function () use ($uuid, $accept, $message, $user, $operation): SessionCancellationRequest {
            $request = $this->em->find(SessionCancellationRequest::class, $uuid) ?? throw Api::notFound();
            $session = $request->session;
            $this->placement->lock($session->event);
            $this->locks->session($session);
            $this->em->refresh($request);
            if (RequestStatus::Open !== $request->status) {
                throw ApiProblemException::conflict('invalid_state', 'Cette demande a déjà été traitée.');
            }
            if (null !== $accept) {
                $this->placement->assertMovable($session);
            }
            $request->status = null === $accept ? RequestStatus::Declined : RequestStatus::Accepted;
            $request->decisionMessage = $message;
            $request->decidedBy = $user;
            $request->decidedAt = $this->clock->now();
            $this->em->flush();
            if (null !== $accept) {
                // Même annulation que `cancelSession` (PROG-09, NOTIF-04). Le motif de l'animateur
                // et le message qui lui répond sont privés : ils ne deviennent pas le motif public.
                $this->sessions->process(new CancelSessionInput($session->version, null, $accept->deleteSlot), $operation, ['id' => $session->id]);
            }
            $this->audit->log(null === $accept ? 'proposal.cancellation.declined' : 'proposal.cancellation.accepted', $request, scope: $session->event);

            return $request;
        });
        if (null !== $request->requestedBy) {
            $this->mailer->send([$request->requestedBy], null === $accept ? 'cancellation_declined' : 'cancellation_accepted', $request->session->event, $this->mailer->sessionParameters($request->session), $message);
        }

        return $this->view->cancellation($request);
    }

    private function request(Session $session, ReasonInput $input, User $user): SessionCancellationRequest
    {
        $this->locks->session($session);
        $this->placement->assertMovable($session);
        if (null !== $this->em->getRepository(SessionCancellationRequest::class)->findOneBy(['session' => $session, 'status' => RequestStatus::Open])) {
            throw ApiProblemException::conflict('request_exists', 'Une demande d\'annulation est déjà ouverte pour cette séance.');
        }
        $request = new SessionCancellationRequest($session, $this->clock->now());
        $request->requestedBy = $user;
        $request->reason = ActivityWriter::text($input->reason);
        $this->em->persist($request);
        $this->digest->add($session->event, DigestKind::CancellationRequest, $request->id);

        return $request;
    }
}
