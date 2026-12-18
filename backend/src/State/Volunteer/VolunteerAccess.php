<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Domain\Event\EventLifecycle;
use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Enum\WishStatus;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\TeamLead;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerTeam;
use App\State\Event\EventAccess;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Qui peut quoi dans le bénévolat d'un évènement (SEC-02, BENO-01, BENO-09). Le responsable
 * d'équipe agit sur **son** équipe seulement ; sur un évènement archivé il n'a plus aucun accès
 * (Q-b06), le gestionnaire garde la lecture.
 */
final readonly class VolunteerAccess
{
    public function __construct(private EntityManagerInterface $em, private EventAccess $events)
    {
    }

    /**
     * Équipes de l'évènement dont le compte est responsable ; aucune sur un évènement archivé.
     *
     * @return list<VolunteerTeam>
     */
    public function ledTeams(Event $event, User $user): array
    {
        if (EventLifecycle::isReadOnly($event->status)) {
            return [];
        }
        /** @var list<VolunteerTeam> $teams */
        $teams = $this->em->createQuery(\sprintf('SELECT t FROM %s t WHERE t.event = :event AND EXISTS (SELECT 1 FROM %s l WHERE l.team = t AND l.user = :user) ORDER BY t.position ASC, t.id ASC', VolunteerTeam::class, TeamLead::class))
            ->setParameters(['event' => $event, 'user' => $user])->getResult();

        return $teams;
    }

    public function isManager(Event $event, User $user): bool
    {
        return $this->events->isManager($event, $user);
    }

    /** Gestionnaire, ou super-administrateur agissant comme tel. */
    public function canManage(Event $event, User $user): bool
    {
        return $this->events->canManage($event, $user);
    }

    public function allowsWrite(Event $event): bool
    {
        return $this->events->allowsWrite($event);
    }

    /**
     * Périmètre de lecture : nul = tout l'évènement (gestionnaire), sinon les équipes du responsable.
     *
     * @return list<VolunteerTeam>|null
     */
    public function scope(Event $event, User $user): ?array
    {
        return $this->canManage($event, $user) ? null : $this->ledTeams($event, $user);
    }

    public function leads(?VolunteerTeam $team, User $user): bool
    {
        return null !== $team
            && !EventLifecycle::isReadOnly($team->event->status)
            && null !== $this->em->getRepository(TeamLead::class)->findOneBy(['team' => $team, 'user' => $user]);
    }

    /** Gestionnaire de l'évènement ou responsable de l'équipe du poste. */
    public function operatesPost(VolunteerPost $post, User $user): bool
    {
        return $this->events->allowsWrite($post->event) && ($this->events->isManager($post->event, $user) || $this->leads($post->team, $user));
    }

    /** Comme `operatesPost`, super-administrateur compris : poste cité dans un corps de requête. */
    public function mayUsePost(VolunteerPost $post, User $user): bool
    {
        return $this->canManage($post->event, $user) || $this->leads($post->team, $user);
    }

    public function isValidatedHost(\App\Entity\Session $session, User $user): bool
    {
        return $this->events->isValidatedHost($session, $user);
    }

    /**
     * BENO-09 : bénévoles acceptés dont un responsable peut lire les coordonnées — ceux qui ont,
     * sur un poste de ses équipes, un souhait (non retiré), une affectation prise en libre-service
     * (non désistée ni retirée) ou une affectation pointée. Une simple affectation posée par un
     * gestionnaire n'ouvre rien.
     *
     * @param list<Volunteer>     $volunteers
     * @param list<VolunteerTeam> $teams
     *
     * @return array<string, true> identifiants de fiche
     */
    public function readableContacts(array $volunteers, array $teams): array
    {
        $accepted = array_values(array_filter($volunteers, static fn (Volunteer $v): bool => VolunteerStatus::Accepted === $v->status));
        if ([] === $accepted || [] === $teams) {
            return [];
        }
        /** @var list<array{id: string}> $wishes */
        $wishes = $this->em->createQuery(\sprintf('SELECT DISTINCT IDENTITY(w.volunteer) AS id FROM %s w JOIN w.post p WHERE w.volunteer IN (:volunteers) AND p.team IN (:teams) AND w.status <> :withdrawn', ShiftWish::class))
            ->setParameters(['volunteers' => $accepted, 'teams' => $teams, 'withdrawn' => WishStatus::Withdrawn])->getScalarResult();
        /** @var list<array{id: string}> $assignments */
        $assignments = $this->em->createQuery(\sprintf('SELECT DISTINCT IDENTITY(a.volunteer) AS id FROM %s a JOIN a.shift s JOIN s.post p WHERE a.volunteer IN (:volunteers) AND p.team IN (:teams) AND (a.status IN (:checked) OR (a.origin = :self AND a.status IN (:kept)))', ShiftAssignment::class))
            ->setParameters([
                'volunteers' => $accepted,
                'teams' => $teams,
                'checked' => [AssignmentStatus::Present, AssignmentStatus::Done],
                'self' => AssignmentOrigin::SelfService,
                'kept' => [AssignmentStatus::Assigned, AssignmentStatus::Absent],
            ])->getScalarResult();

        return array_fill_keys([...array_column($wishes, 'id'), ...array_column($assignments, 'id')], true);
    }
}
