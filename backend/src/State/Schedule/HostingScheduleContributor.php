<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\ApiResource\Schedule\MyScheduleItem;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Mon programme » : les séances que le compte anime (animateur validé), sur des évènements
 * publiés (SEC-25). L'état est celui de la séance (`planned`, `cancelled`).
 */
final readonly class HostingScheduleContributor implements MyScheduleContributor
{
    public const string KIND = 'hosting';

    public function __construct(private EntityManagerInterface $em, private ScheduleReader $reader)
    {
    }

    public function items(User $user, ?Event $event): iterable
    {
        $qb = $this->em->createQueryBuilder()
            ->select('s', 'e', 'l')->from(Session::class, 's')->join('s.event', 'e')->join('s.location', 'l')
            ->where(\sprintf('EXISTS (SELECT 1 FROM %s h WHERE h.session = s AND h.user = :user)', SessionHost::class))
            ->andWhere('e.status = :published')
            ->setParameter('user', $user)->setParameter('published', EventStatus::Published);
        if (null !== $event) {
            $qb->andWhere('s.event = :event')->setParameter('event', $event);
        }
        /** @var list<Session> $sessions */
        $sessions = $qb->getQuery()->getResult();
        foreach ($sessions as $session) {
            $zone = new \DateTimeZone($session->event->timezone);
            yield new MyScheduleItem(
                kind: self::KIND,
                id: $session->id,
                eventId: $session->event->id,
                eventName: $session->event->name,
                title: $session->title,
                startsAt: $session->startsAt->setTimezone($zone),
                endsAt: $session->endsAt->setTimezone($zone),
                status: $session->status->value,
                timezone: $session->event->timezone,
                locationFullName: $this->reader->fullName($session->location),
            );
        }
    }
}
