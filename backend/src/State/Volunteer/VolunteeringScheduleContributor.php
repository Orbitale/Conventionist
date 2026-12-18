<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\ApiResource\Schedule\MyScheduleItem;
use App\Domain\Volunteer\AssignmentTransitions;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\User;
use App\State\Schedule\MyScheduleContributor;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Mon programme » : les créneaux où le compte est affecté, sur des évènements publiés (SEC-25).
 * Un souhait n'y figure jamais : il n'engage pas (BEN-09).
 */
final readonly class VolunteeringScheduleContributor implements MyScheduleContributor
{
    public const string KIND = 'volunteering';

    public function __construct(private EntityManagerInterface $em, private VolunteerView $view)
    {
    }

    public function items(User $user, ?Event $event): iterable
    {
        $qb = $this->em->createQueryBuilder()
            ->select('a', 's', 'p', 'e', 'l')->from(ShiftAssignment::class, 'a')
            ->join('a.volunteer', 'v')->join('a.shift', 's')->join('s.post', 'p')->join('s.event', 'e')->leftJoin('p.location', 'l')
            ->where('v.user = :user AND a.status IN (:active) AND e.status = :published')
            ->setParameter('user', $user)->setParameter('active', AssignmentTransitions::ACTIVE)->setParameter('published', EventStatus::Published)
            ->orderBy('s.startsAt', 'ASC');
        if (null !== $event) {
            $qb->andWhere('s.event = :event')->setParameter('event', $event);
        }
        /** @var list<ShiftAssignment> $assignments */
        $assignments = $qb->getQuery()->getResult();
        foreach ($assignments as $assignment) {
            $shift = $assignment->shift;
            yield new MyScheduleItem(
                kind: self::KIND,
                id: $assignment->id,
                eventId: $shift->event->id,
                eventName: $shift->event->name,
                title: $shift->post->name,
                startsAt: VolunteerView::local($shift->startsAt, $shift->event),
                endsAt: VolunteerView::local($shift->endsAt, $shift->event),
                status: $assignment->status->value,
                timezone: $shift->event->timezone,
                locationFullName: $this->view->place($shift->post),
            );
        }
    }
}
