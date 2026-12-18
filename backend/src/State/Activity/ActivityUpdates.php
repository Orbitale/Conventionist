<?php

declare(strict_types=1);

namespace App\State\Activity;

use App\Domain\Activity\PublicContent;
use App\Entity\Activity;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\ActivityUpdateKind;
use App\Entity\Enum\DigestKind;
use App\Entity\Enum\RequestStatus;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\User;
use App\State\Proposal\ManagerDigest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Demandes de mise à jour après placement (PROP-14) : la copie figée des séances ne change jamais
 * sans la validation d'un gestionnaire de l'évènement. Dans une transaction, activité verrouillée.
 */
final readonly class ActivityUpdates
{
    public function __construct(
        private EntityManagerInterface $em,
        private ActivityReader $activities,
        private ManagerDigest $digest,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Une demande `content` ouverte par évènement concerné. Une nouvelle modification **remplace**
     * la demande ouverte (nouvel identifiant) : un gestionnaire ne peut pas accepter un contenu
     * qu'il n'a pas lu. Un retour au contenu publié la retire.
     */
    public function contentChanged(Activity $activity, User $author): void
    {
        $content = PublicContent::ofActivity($activity);
        foreach ($this->activities->runningEvents($activity) as $event) {
            $open = $this->em->getRepository(ActivityUpdateRequest::class)->findOneBy(['activity' => $activity, 'event' => $event, 'kind' => ActivityUpdateKind::Content, 'status' => RequestStatus::Open]);
            $published = array_all($this->activities->plannedSessions($activity, $event), static fn (Session $s): bool => PublicContent::ofSession($s)->equals($content));
            if (null !== $open) {
                if (!$published && true === PublicContent::ofRequest($open)?->equals($content)) {
                    continue;
                }
                $this->em->remove($open);
                $this->em->flush();
            }
            if ($published) {
                continue;
            }
            $request = new ActivityUpdateRequest($activity, $event, ActivityUpdateKind::Content, $this->clock->now());
            $request->name = $content->name;
            $request->activityType = $content->type;
            $request->description = $content->description;
            $request->audience = $content->audience;
            $request->requestedBy = $author;
            $this->em->persist($request);
            $this->digest->add($event, DigestKind::ActivityUpdate, $request->id);
        }
    }

    /**
     * Un co-animateur ajouté après un placement n'apparaît nulle part avant validation.
     */
    public function hostAdded(Activity $activity, User $host, User $requestedBy): void
    {
        foreach ($this->activities->runningEvents($activity) as $event) {
            if (null !== $this->em->getRepository(ActivityUpdateRequest::class)->findOneBy(['activity' => $activity, 'event' => $event, 'kind' => ActivityUpdateKind::HostAdded, 'status' => RequestStatus::Open, 'host' => $host])) {
                continue;
            }
            $request = new ActivityUpdateRequest($activity, $event, ActivityUpdateKind::HostAdded, $this->clock->now());
            $request->host = $host;
            $request->requestedBy = $requestedBy;
            $this->em->persist($request);
            $this->digest->add($event, DigestKind::ActivityUpdate, $request->id);
        }
    }

    /**
     * Retrait d'un animateur : effet immédiat (SEC-11). Ses demandes ouvertes disparaissent et il
     * quitte les séances planifiées des évènements non terminés — il n'a plus accès aux inscrits.
     * Ailleurs (séances annulées, évènements terminés), la copie garde son nom affiché, sans lien
     * vers le compte : l'historique reste, l'accès cesse (PROP-14).
     */
    public function hostRemoved(Activity $activity, User $host): void
    {
        foreach ($this->em->getRepository(ActivityUpdateRequest::class)->findBy(['activity' => $activity, 'host' => $host, 'status' => RequestStatus::Open]) as $request) {
            $this->em->remove($request);
        }
        foreach ($this->activities->runningEvents($activity) as $event) {
            foreach ($this->activities->plannedSessions($activity, $event) as $session) {
                foreach ($this->em->getRepository(SessionHost::class)->findBy(['session' => $session, 'user' => $host]) as $row) {
                    $this->em->remove($row);
                }
            }
        }
        $this->em->flush();
        $this->em->createQuery(\sprintf('UPDATE %s h SET h.user = NULL WHERE h.user = :user AND h.session IN (SELECT s.id FROM %s s WHERE s.activity = :activity)', SessionHost::class, Session::class))
            ->setParameters(['user' => $host, 'activity' => $activity])->execute();
    }

    /**
     * Validation par un gestionnaire : la copie figée des séances planifiées de l'évènement suit.
     */
    public function apply(ActivityUpdateRequest $request): void
    {
        $sessions = $this->activities->plannedSessions($request->activity, $request->event);
        $content = PublicContent::ofRequest($request);
        if (ActivityUpdateKind::Content === $request->kind && null !== $content) {
            foreach ($sessions as $session) {
                $content->applyTo($session);
            }
        }
        if (ActivityUpdateKind::HostAdded === $request->kind && null !== $request->host) {
            foreach ($sessions as $session) {
                $rows = $this->em->getRepository(SessionHost::class)->findBy(['session' => $session]);
                if (array_any($rows, static fn (SessionHost $h): bool => $h->user === $request->host)) {
                    continue;
                }
                $row = new SessionHost($session, $request->host->getDisplayName());
                $row->user = $request->host;
                $row->position = \count($rows);
                $this->em->persist($row);
            }
        }
    }
}
