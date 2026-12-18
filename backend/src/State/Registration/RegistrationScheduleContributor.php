<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\ApiResource\Schedule\MyScheduleItem;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use App\State\Schedule\MyScheduleContributor;
use App\State\Schedule\ScheduleReader;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Mon programme » (PUB-08) : les inscriptions du compte sur des évènements publiés, avec leur
 * état (`confirmed`, `cancelled`, `cancelled_by_organizer`).
 */
final readonly class RegistrationScheduleContributor implements MyScheduleContributor
{
    public const string KIND = 'registration';

    public function __construct(private EntityManagerInterface $em, private ScheduleReader $reader)
    {
    }

    public function items(User $user, ?Event $event): iterable
    {
        $qb = $this->em->createQueryBuilder()
            ->select('r', 's', 'e', 'l')->from(Registration::class, 'r')
            ->join('r.session', 's')->join('s.event', 'e')->join('s.location', 'l')
            ->where('r.user = :user AND e.status = :published')
            ->setParameter('user', $user)->setParameter('published', EventStatus::Published);
        if (null !== $event) {
            $qb->andWhere('s.event = :event')->setParameter('event', $event);
        }
        /** @var list<Registration> $registrations */
        $registrations = $qb->getQuery()->getResult();
        foreach ($registrations as $registration) {
            $session = $registration->session;
            $zone = new \DateTimeZone($session->event->timezone);
            yield new MyScheduleItem(
                kind: self::KIND,
                id: $registration->id,
                eventId: $session->event->id,
                eventName: $session->event->name,
                title: $session->title,
                startsAt: $session->startsAt->setTimezone($zone),
                endsAt: $session->endsAt->setTimezone($zone),
                status: $registration->status->value,
                timezone: $session->event->timezone,
                locationFullName: $this->reader->fullName($session->location),
            );
        }
    }
}
