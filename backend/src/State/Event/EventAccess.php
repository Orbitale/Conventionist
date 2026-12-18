<?php

declare(strict_types=1);

namespace App\State\Event;

use App\Domain\Event\EventLifecycle;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Proposal;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\TeamLead;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Entity\Volunteer;
use App\Security\Http\ApiProblemException;
use App\Security\Voter\SuperAdminOverride;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Qui est quoi sur un évènement (SEC-02) : gestionnaire, animateur validé d'une séance, compte
 * ayant un lien avec l'évènement. Lu en base à chaque requête : un retrait prend effet tout de
 * suite (SEC-11). Service partagé avec les chantiers C3b, C4 et C5, qui passent d'ordinaire par
 * les voters `EVENT_MANAGE` / `EVENT_READ`.
 */
final readonly class EventAccess
{
    public const string ROLE_MANAGER = 'manager';
    public const string ROLE_TEAM_LEAD = 'team_lead';
    public const string ROLE_HOST = 'host';
    public const string ROLE_VOLUNTEER = 'volunteer';
    public const string ROLE_ATTENDEE = 'attendee';

    public function __construct(
        private EntityManagerInterface $em,
        private SuperAdminOverride $superAdmin,
        private RequestStack $requests,
    ) {
    }

    public function isManager(Event $event, User $user): bool
    {
        return null !== $this->managerRow($event, $user);
    }

    public function managerRow(Event $event, User $user): ?EventManager
    {
        return $this->em->getRepository(EventManager::class)->findOneBy(['event' => $event, 'user' => $user]);
    }

    /**
     * Gestionnaires de l'évènement, du plus ancien au plus récent.
     *
     * @return list<EventManager>
     */
    public function managers(Event $event): array
    {
        /** @var list<EventManager> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('m', 'u')->from(EventManager::class, 'm')->join('m.user', 'u')
            ->where('m.event = :event')->setParameter('event', $event)
            ->orderBy('m.addedAt', 'ASC')->addOrderBy('m.id', 'ASC')
            ->getQuery()->getResult();

        return $rows;
    }

    /**
     * Gestionnaires au compte actif, par identifiant d'évènement ; zéro : évènement orphelin (INST-06).
     *
     * @param list<Event> $events
     *
     * @return array<string, int>
     */
    public function activeManagerCounts(array $events): array
    {
        $counts = [];
        foreach ($events as $event) {
            $counts[$event->id->toRfc4122()] = 0;
        }
        /** @var list<EventManager> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('m', 'u')->from(EventManager::class, 'm')->join('m.user', 'u')
            ->where('m.event IN (:events)')->setParameter('events', $events)
            ->getQuery()->getResult();
        foreach ($rows as $manager) {
            if ($manager->user->isActive()) {
                ++$counts[$manager->event->id->toRfc4122()];
            }
        }

        return $counts;
    }

    /**
     * Super-administrateur avec second facteur actif : agit comme gestionnaire de tout (ROL-06).
     */
    public function isSuperAdmin(?User $user): bool
    {
        return $this->superAdmin->applies($user);
    }

    public function canManage(Event $event, ?User $user): bool
    {
        return null !== $user && ($this->isManager($event, $user) || $this->isSuperAdmin($user));
    }

    /**
     * ROL-03 : un évènement se rattache à un lieu dont l'auteur est gestionnaire ou organisateur
     * autorisé (ou super-administrateur).
     */
    public function canOrganizeAt(Venue $venue, User $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        foreach ([VenueManager::class, VenueAuthorizedOrganizer::class] as $role) {
            if (null !== $this->em->getRepository($role)->findOneBy(['venue' => $venue, 'user' => $user])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Un évènement archivé est en lecture seule (EVT-11) : seules les requêtes de lecture passent.
     * Hors requête HTTP (commande, tâche planifiée), l'appelant décide lui-même.
     */
    public function allowsWrite(Event $event): bool
    {
        if (!EventLifecycle::isReadOnly($event->status)) {
            return true;
        }
        $request = $this->requests->getMainRequest();

        return null !== $request && $request->isMethodSafe();
    }

    /**
     * Verrou d'une acceptation d'invitation (ROL-04) : le retrait d'un gestionnaire prend le même.
     * Un évènement archivé est en lecture seule (EVT-11) ; l'invitation y reste en attente.
     */
    public function lockForInvitation(Event $event): void
    {
        $this->em->refresh($event, LockMode::PESSIMISTIC_WRITE);
        if (EventLifecycle::isReadOnly($event->status)) {
            throw ApiProblemException::conflict('invalid_state', 'Cet évènement est archivé.', ['reason' => 'event_unavailable']);
        }
    }

    /**
     * Animateur validé d'une séance : sa ligne figure dans la copie figée (PROP-14).
     */
    public function isValidatedHost(Session $session, User $user): bool
    {
        return null !== $this->em->getRepository(SessionHost::class)->findOneBy(['session' => $session, 'user' => $user]);
    }

    /**
     * Liens du compte avec l'évènement (`EVENT_ACCESS`, CPT-07, SEC-25) : gestionnaire, responsable
     * d'équipe, animateur validé d'une séance ou auteur d'une proposition, bénévole, inscrit. Ne
     * comptent pas : une candidature refusée ou retirée, une inscription annulée, une proposition
     * retirée, une invitation non acceptée, un co-animateur pas encore validé.
     *
     * @return list<self::ROLE_*>
     */
    public function roles(Event $event, User $user): array
    {
        $roles = [];
        if ($this->isManager($event, $user)) {
            $roles[] = self::ROLE_MANAGER;
        }
        if ($this->exists(\sprintf('SELECT 1 FROM %s l JOIN l.team t WHERE t.event = :event AND l.user = :user', TeamLead::class), $event, $user)) {
            $roles[] = self::ROLE_TEAM_LEAD;
        }
        if ($this->exists(\sprintf('SELECT 1 FROM %s h JOIN h.session s WHERE s.event = :event AND h.user = :user', SessionHost::class), $event, $user)
            || $this->exists(\sprintf('SELECT 1 FROM %s p WHERE p.event = :event AND p.status <> :withdrawn AND p.submittedBy = :user', Proposal::class), $event, $user, ['withdrawn' => ProposalStatus::Withdrawn])) {
            $roles[] = self::ROLE_HOST;
        }
        if ($this->exists(\sprintf('SELECT 1 FROM %s v WHERE v.event = :event AND v.user = :user AND v.status IN (:active)', Volunteer::class), $event, $user, ['active' => [VolunteerStatus::PendingConfirmation, VolunteerStatus::Pending, VolunteerStatus::Accepted]])) {
            $roles[] = self::ROLE_VOLUNTEER;
        }
        if ($this->exists(\sprintf('SELECT 1 FROM %s r JOIN r.session s WHERE s.event = :event AND r.user = :user AND r.status IN (:active)', Registration::class), $event, $user, ['active' => [RegistrationStatus::Pending, RegistrationStatus::Confirmed]])) {
            $roles[] = self::ROLE_ATTENDEE;
        }

        return $roles;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function exists(string $dql, Event $event, User $user, array $parameters = []): bool
    {
        return [] !== $this->em->createQuery($dql)
            ->setParameters(['event' => $event, 'user' => $user] + $parameters)
            ->setMaxResults(1)
            ->getScalarResult();
    }
}
