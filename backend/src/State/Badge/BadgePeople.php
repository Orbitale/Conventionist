<?php

declare(strict_types=1);

namespace App\State\Badge;

use App\Domain\Badge\BadgePerson;
use App\Domain\Badge\MainDutyRule;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\BadgeKind;
use App\Entity\Enum\SessionStatus;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\SessionHost;
use App\Entity\ShiftAssignment;
use App\Entity\Volunteer;
use App\State\Event\EventAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Personnes d'un évènement à qui faire un badge (BADGE-02, BADGE-03) : bénévoles acceptés,
 * animateurs validés des séances non annulées, gestionnaires.
 */
final readonly class BadgePeople
{
    private const array ACTIVE = [AssignmentStatus::Assigned, AssignmentStatus::Present, AssignmentStatus::Done];

    public function __construct(private EntityManagerInterface $em, private EventAccess $access)
    {
    }

    /**
     * @return list<BadgePerson>
     */
    public function eligible(Event $event, BadgeKind $kind): array
    {
        return match ($kind) {
            BadgeKind::Volunteer => $this->volunteers($event),
            BadgeKind::Host => $this->hosts($event),
            BadgeKind::Custom => [],
        };
    }

    /**
     * Candidatures acceptées ; ligne secondaire : équipe ou poste principal. `$teamId`, `$postId` :
     * seulement les personnes qui y ont une affectation active.
     *
     * @return list<BadgePerson>
     */
    public function volunteers(Event $event, ?Uuid $teamId = null, ?Uuid $postId = null): array
    {
        /** @var list<ShiftAssignment> $assignments */
        $assignments = $this->em->createQueryBuilder()
            ->select('a', 's', 'p', 't')->from(ShiftAssignment::class, 'a')
            ->join('a.shift', 's')->join('s.post', 'p')->leftJoin('p.team', 't')
            ->where('s.event = :event')->andWhere('a.status IN (:active)')
            ->setParameter('event', $event)->setParameter('active', self::ACTIVE)
            ->getQuery()->getResult();
        $duties = $matching = [];
        foreach ($assignments as $assignment) {
            $volunteer = $assignment->volunteer->id->toRfc4122();
            $shift = $assignment->shift;
            $duties[$volunteer][] = ['team' => $shift->post->team?->name, 'post' => $shift->post->name, 'startsAt' => $shift->startsAt, 'endsAt' => $shift->endsAt];
            if ((null === $teamId || true === $shift->post->team?->id->equals($teamId)) && (null === $postId || $shift->post->id->equals($postId))) {
                $matching[$volunteer] = true;
            }
        }

        /** @var list<Volunteer> $volunteers */
        $volunteers = $this->em->createQueryBuilder()->select('v')->from(Volunteer::class, 'v')
            ->where('v.event = :event')->andWhere('v.status = :accepted')->andWhere('v.anonymizedAt IS NULL')
            ->setParameter('event', $event)->setParameter('accepted', VolunteerStatus::Accepted)
            ->orderBy('v.createdAt', 'ASC')->addOrderBy('v.id', 'ASC')
            ->getQuery()->getResult();
        $people = [];
        foreach ($volunteers as $volunteer) {
            $id = $volunteer->id->toRfc4122();
            if ((null === $teamId && null === $postId) || isset($matching[$id])) {
                $people[] = BadgePerson::volunteer($volunteer->id, $volunteer->name, MainDutyRule::label($duties[$id] ?? []));
            }
        }

        return $people;
    }

    /**
     * Animateurs validés (copie figée des séances, PROP-14) des séances planifiées ; ligne
     * secondaire : titre de la première séance. Un animateur en texte libre d'une activité de
     * l'organisation compte pour une personne par activité.
     *
     * @return list<BadgePerson>
     */
    public function hosts(Event $event): array
    {
        /** @var list<SessionHost> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('h', 's', 'a', 'u')->from(SessionHost::class, 'h')
            ->join('h.session', 's')->join('s.activity', 'a')->leftJoin('h.user', 'u')
            ->where('s.event = :event')->andWhere('s.status = :planned')
            ->setParameter('event', $event)->setParameter('planned', SessionStatus::Planned)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('s.id', 'ASC')->addOrderBy('h.position', 'ASC')
            ->getQuery()->getResult();
        $people = [];
        foreach ($rows as $row) {
            $activity = $row->session->activity;
            if (null !== $row->user) {
                $person = $row->user->isDeleted() ? null : BadgePerson::account($row->user->getId(), $row->user->getDisplayName(), $row->session->title);
            } else {
                $person = true === $activity->organizerEvent?->id->equals($event->id) && null !== $activity->hostDisplayName
                    ? BadgePerson::activity($activity->id, $activity->hostDisplayName, $row->session->title)
                    : null;
            }
            if (null !== $person) {
                $people[$person->key] ??= $person;
            }
        }

        return array_values($people);
    }

    /**
     * @return list<BadgePerson>
     */
    public function managers(Event $event): array
    {
        return array_map(static fn (EventManager $row): BadgePerson => BadgePerson::account($row->user->getId(), $row->user->getDisplayName(), null), $this->access->managers($event));
    }
}
