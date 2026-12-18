<?php

declare(strict_types=1);

namespace App\State\Activity;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Invitation\InvitationManager;
use App\ApiResource\Activity\ActivityInput;
use App\ApiResource\Activity\ActivityUpdateRequestForManager;
use App\ApiResource\Activity\MyActivity;
use App\ApiResource\Activity\UpdateActivityInput;
use App\ApiResource\Common\MessageInput;
use App\Domain\Activity\ActivityLimits;
use App\Domain\Activity\PublicContent;
use App\Domain\Registration\Audit\HostingAudit;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\ActivityUpdateKind;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\RequestStatus;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Session\CurrentSession;
use App\State\Event\Api;
use App\State\Proposal\HostMailer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Écritures sur les activités (PROP-02, PROP-03, PROP-12) et décisions des gestionnaires sur leurs
 * mises à jour (PROP-14).
 *
 * @implements ProcessorInterface<mixed, MyActivity|ActivityUpdateRequestForManager|null>
 */
final readonly class ActivityProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ActivityReader $activities,
        private ActivityWriter $writer,
        private ActivityUpdates $updates,
        private ActivityView $view,
        private Locks $locks,
        private CurrentSession $session,
        private InvitationManager $invitations,
        private HostMailer $mailer,
        private HostingAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MyActivity|ActivityUpdateRequestForManager|null
    {
        $user = $this->session->requireUser();
        $id = Api::operationId($operation);
        if ($data instanceof ActivityInput) {
            return $this->view->mine([Api::transaction($this->em, fn (): Activity => $this->writer->create($user, $data))], $user)[0];
        }
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();

        if ('acceptActivityUpdate' === $id || 'declineActivityUpdate' === $id) {
            $request = Api::transaction($this->em, fn (): ActivityUpdateRequest => $this->decide($uuid, 'acceptActivityUpdate' === $id, $user));
            $this->notifyDecision($request, $data instanceof MessageInput ? ActivityWriter::text($data->message) : null);

            return $this->view->updateRequest($request);
        }

        return Api::transaction($this->em, function () use ($id, $uuid, $data, $user): ?MyActivity {
            if ($data instanceof UpdateActivityInput) {
                return $this->update($this->em->find(Activity::class, $uuid) ?? throw Api::notFound(), $data, $user);
            }
            if ('deleteActivity' === $id) {
                $this->delete($this->em->find(Activity::class, $uuid) ?? throw Api::notFound());
            } else {
                $this->removeHost($this->em->find(ActivityHost::class, $uuid) ?? throw Api::notFound());
            }

            return null;
        });
    }

    private function update(Activity $activity, UpdateActivityInput $input, User $user): MyActivity
    {
        $this->locks->activity($activity);
        Api::checkVersion($activity->version, $input->version);
        $before = PublicContent::ofActivity($activity);
        $this->writer->fill($activity, $input);
        if (!PublicContent::ofActivity($activity)->equals($before)) {
            $this->updates->contentChanged($activity, $user);
        }
        $this->em->flush();

        return $this->view->mine([$activity], $user)[0];
    }

    /**
     * PROP-12, RT-03 : refusé tant qu'il reste une proposition non retirée ou une séance, même
     * annulée. Tout ce qui bloque appartient aux propositions de l'animateur : il peut le lire.
     */
    private function delete(Activity $activity): void
    {
        $this->locks->activity($activity);
        $blockers = [];
        /** @var list<Proposal> $proposals */
        $proposals = $this->em->createQuery(\sprintf('SELECT p, e FROM %s p JOIN p.event e WHERE p.activity = :activity AND p.status <> :withdrawn ORDER BY p.createdAt ASC', Proposal::class))
            ->setParameters(['activity' => $activity, 'withdrawn' => ProposalStatus::Withdrawn])->getResult();
        foreach ($proposals as $proposal) {
            $blockers[] = ['code' => 'proposal', 'objectType' => 'Proposal', 'objectId' => $proposal->id->toRfc4122(), 'label' => $proposal->event->name, 'count' => 1];
        }
        /** @var list<array{id: Uuid, name: string, total: int|string}> $sessions */
        $sessions = $this->em->createQuery(\sprintf('SELECT e.id AS id, e.name AS name, COUNT(s.id) AS total FROM %s s JOIN s.event e WHERE s.activity = :activity GROUP BY e.id, e.name ORDER BY e.name ASC', Session::class))
            ->setParameter('activity', $activity)->getArrayResult();
        foreach ($sessions as $row) {
            $blockers[] = ['code' => 'sessions', 'objectType' => 'Session', 'objectId' => null, 'label' => $row['name'], 'count' => (int) $row['total']];
        }
        if ([] !== $blockers) {
            throw ApiProblemException::conflict('has_dependents', 'L\'activité a encore une proposition ou une séance.', ['blockers' => $blockers, 'hiddenCount' => 0]);
        }

        $this->invitations->revokeAllForTarget(CoHostInvitationType::CODE, $activity);
        // Les propositions retirées n'intéressent plus personne : elles partent avec l'activité.
        $this->em->createQuery(\sprintf('DELETE FROM %s p WHERE p.activity = :activity', Proposal::class))->setParameter('activity', $activity)->execute();
        $this->audit->log('activity.activity.deleted', $activity, ['name' => $activity->name]);
        $this->em->remove($activity);
    }

    /**
     * PROP-03, SEC-14 : jamais sans animateur, même si les deux derniers se retirent ensemble.
     */
    private function removeHost(ActivityHost $host): void
    {
        $activity = $host->activity;
        $removed = $host->user;
        $id = $host->id;
        $this->locks->activity($activity);
        $hosts = $this->activities->hosts($activity);
        if (!array_any($hosts, static fn (ActivityHost $h): bool => $h->id->equals($id))) {
            throw Api::notFound();
        }
        if (null === $activity->organizerEvent && !ActivityLimits::canRemoveHost(\count($hosts))) {
            throw ApiProblemException::conflict('last_host', 'Une activité garde au moins un animateur.');
        }
        $this->updates->hostRemoved($activity, $removed);
        $this->em->remove($host);
        $this->invitations->revokeSentBy($removed, $activity);
        $this->audit->log('activity.host.removed', $activity, ['self' => $removed->getId()->equals($this->session->requireUser()->getId())], scope: $activity->organizerEvent);
    }

    private function decide(Uuid $id, bool $accept, User $user): ActivityUpdateRequest
    {
        $request = $this->em->find(ActivityUpdateRequest::class, $id) ?? throw Api::notFound();
        $this->locks->activity($request->activity);
        // Relue sous verrou : l'animateur a pu la remplacer par un nouveau contenu entre-temps.
        $current = $this->em->createQuery(\sprintf('SELECT r.status FROM %s r WHERE r.id = :id', ActivityUpdateRequest::class))->setParameter('id', $id->toRfc4122())->getOneOrNullResult();
        if (null === $current) {
            throw Api::notFound();
        }
        $this->em->refresh($request);
        if (RequestStatus::Open !== $request->status) {
            throw ApiProblemException::conflict('invalid_state', 'Cette demande a déjà été traitée.');
        }
        if ($accept) {
            if (null !== $request->host && (!$request->host->isActive() || !$this->activities->isHost($request->activity, $request->host))) {
                throw ApiProblemException::conflict('invalid_state', 'Cette personne n\'anime plus l\'activité.');
            }
            $this->updates->apply($request);
        }
        $request->status = $accept ? RequestStatus::Accepted : RequestStatus::Declined;
        $request->decidedBy = $user;
        $request->decidedAt = $this->clock->now();
        $this->audit->log($accept ? 'activity.update.accepted' : 'activity.update.declined', $request, ['kind' => $request->kind->value], scope: $request->event);

        return $request;
    }

    /**
     * NOTIF-09 : l'auteur de la demande et, pour un ajout, le co-animateur concerné.
     */
    private function notifyDecision(ActivityUpdateRequest $request, ?string $message): void
    {
        $key = (ActivityUpdateKind::Content === $request->kind ? 'activity_update' : 'activity_host').(RequestStatus::Accepted === $request->status ? '_accepted' : '_declined');
        $this->mailer->send(array_values(array_filter([$request->requestedBy, $request->host])), $key, $request->event, ['object' => $request->activity->name], $message);
    }
}
