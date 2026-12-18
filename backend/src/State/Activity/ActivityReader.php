<?php

declare(strict_types=1);

namespace App\State\Activity;

use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\Session;
use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Lectures communes des activités d'animateur : qui anime, où l'activité est placée. Service
 * partagé avec les propositions (C3b), le bénévolat (C4) et les badges (C5).
 */
final readonly class ActivityReader
{
    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock)
    {
    }

    public function isHost(Activity $activity, User $user): bool
    {
        return null !== $this->em->getRepository(ActivityHost::class)->findOneBy(['activity' => $activity, 'user' => $user]);
    }

    /**
     * Animateurs de l'activité, du plus ancien au plus récent.
     *
     * @return list<ActivityHost>
     */
    public function hosts(Activity $activity): array
    {
        return $this->hostsOf([$activity])[$activity->id->toRfc4122()] ?? [];
    }

    /**
     * @param list<Activity> $activities
     *
     * @return array<string, list<ActivityHost>> par identifiant d'activité
     */
    public function hostsOf(array $activities): array
    {
        if ([] === $activities) {
            return [];
        }
        /** @var list<ActivityHost> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('h', 'u')->from(ActivityHost::class, 'h')->join('h.user', 'u')
            ->where('h.activity IN (:activities)')->setParameter('activities', $activities)
            ->orderBy('h.addedAt', 'ASC')->addOrderBy('h.id', 'ASC')
            ->getQuery()->getResult();
        $hosts = [];
        foreach ($rows as $row) {
            $hosts[$row->activity->id->toRfc4122()][] = $row;
        }

        return $hosts;
    }

    /**
     * Animateurs joignables : comptes actifs.
     *
     * @return list<User>
     */
    public function activeHosts(Activity $activity): array
    {
        return array_values(array_filter(array_map(static fn (ActivityHost $h): User => $h->user, $this->hosts($activity)), static fn (User $u): bool => $u->isActive()));
    }

    /**
     * Activités d'animateur du compte (jamais celles de l'organisation dont il est l'invité).
     *
     * @return list<Activity>
     */
    public function activitiesOf(User $user): array
    {
        /** @var list<Activity> $activities */
        $activities = $this->em->createQueryBuilder()
            ->select('a')->from(Activity::class, 'a')
            ->where(\sprintf('EXISTS (SELECT 1 FROM %s h WHERE h.activity = a AND h.user = :user)', ActivityHost::class))
            ->andWhere('a.organizerEvent IS NULL')
            ->setParameter('user', $user)
            ->orderBy('a.name', 'ASC')->addOrderBy('a.id', 'ASC')
            ->getQuery()->getResult();

        return $activities;
    }

    /**
     * Séances planifiées de l'activité dans un évènement, chronologiques.
     *
     * @return list<Session>
     */
    public function plannedSessions(Activity $activity, Event $event): array
    {
        return $this->em->getRepository(Session::class)->findBy(['activity' => $activity, 'event' => $event, 'status' => SessionStatus::Planned], ['startsAt' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * PROP-14 : évènements non terminés (ni archivés) où l'activité a au moins une séance planifiée.
     *
     * @return list<Event>
     */
    public function runningEvents(Activity $activity): array
    {
        /** @var list<Event> $events */
        $events = $this->em->createQueryBuilder()
            ->select('e')->from(Event::class, 'e')
            ->where(\sprintf('EXISTS (SELECT 1 FROM %s s WHERE s.event = e AND s.activity = :activity AND s.status = :planned)', Session::class))
            ->andWhere('e.endsAt > :now AND e.status <> :archived')
            ->setParameter('activity', $activity)->setParameter('planned', SessionStatus::Planned)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)->setParameter('archived', EventStatus::Archived)
            ->orderBy('e.startsAt', 'ASC')->addOrderBy('e.id', 'ASC')
            ->getQuery()->getResult();

        return $events;
    }
}
