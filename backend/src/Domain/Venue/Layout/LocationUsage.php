<?php

declare(strict_types=1);

namespace App\Domain\Venue\Layout;

use App\Domain\Venue\Blockers;
use App\Domain\Venue\EventVisibility;
use App\Domain\Venue\Tree\LocationTree;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\MapElement;
use App\Entity\Session;
use App\Entity\TimeSlot;
use App\Entity\VolunteerPost;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ce qui référence des emplacements (LIEU-06, PLAN-13) : éléments de plan, créneaux, séances,
 * postes bénévoles. Sert à refuser une suppression en nommant ce qui bloque (RT-03), dans la limite
 * de ce que le demandeur peut lire (SEC-21) : un plan du lieu est toujours nommé ; un créneau, une
 * séance ou un poste ne l'est que si le demandeur gère l'évènement — sinon il est compté.
 */
final readonly class LocationUsage
{
    public function __construct(private EntityManagerInterface $em, private EventVisibility $events)
    {
    }

    /**
     * @param list<Location> $locations emplacements examinés (un sous-arbre)
     *
     * @return array{blockers: Blockers, archivedOnly: bool} `archivedOnly` : plus rien d'autre que des évènements archivés ne les référence (LIEU-06 : désactiver, pas supprimer)
     */
    public function dependents(array $locations, LocationTree $tree): array
    {
        $blockers = new Blockers();
        $live = 0;
        $archived = 0;

        /** @var list<MapElement> $elements */
        $elements = $this->em->createQueryBuilder()->select('e', 'm')->from(MapElement::class, 'e')->join('e.map', 'm')
            ->where('e.location IN (:locations)')->setParameter('locations', $locations)
            ->orderBy('m.position', 'ASC')->addOrderBy('e.number', 'ASC')->getQuery()->getResult();
        foreach ($elements as $element) {
            ++$live;
            $blockers->add('map_element', 'venue_map', $element->map->id->toRfc4122(), \sprintf('%s — %s', $element->map->name, $tree->fullName($element->location)));
        }

        $references = [
            ['time_slot', TimeSlot::class, '1 = 1', static fn (TimeSlot $s): string => self::period($s->event, $s->startsAt, $s->endsAt)],
            // Une séance planifiée est déjà comptée par son créneau ; une séance annulée garde son emplacement.
            ['session', Session::class, 'x.timeSlot IS NULL', static fn (Session $s): string => $s->title],
            ['volunteer_post', VolunteerPost::class, '1 = 1', static fn (VolunteerPost $p): string => $p->name],
        ];
        foreach ($references as [$code, $class, $condition, $describe]) {
            /** @var list<TimeSlot|Session|VolunteerPost> $rows */
            $rows = $this->em->createQueryBuilder()->select('x', 'ev')->from($class, 'x')->join('x.event', 'ev')
                ->where('x.location IN (:locations)')->andWhere($condition)->setParameter('locations', $locations)
                ->orderBy('x.id', 'ASC')->getQuery()->getResult();
            foreach ($rows as $row) {
                $event = $row->event;
                if (EventStatus::Archived === $event->status) {
                    ++$archived;
                    continue;
                }
                ++$live;
                if ($this->events->canReadDetails($event)) {
                    \assert(null !== $row->location);
                    $blockers->add($code, $code, $row->id->toRfc4122(), \sprintf('%s — %s : %s', $event->name, $tree->fullName($row->location), $describe($row)));
                } else {
                    $blockers->hide();
                }
            }
        }

        if (0 === $live && $archived > 0) {
            $blockers->hide($archived);
        }

        return ['blockers' => $blockers, 'archivedOnly' => 0 === $live && $archived > 0];
    }

    /**
     * Chevauchements que créerait le rattachement de `$moved` (et de ses descendants) sous
     * `$newAncestors` (PROG-R2) : un créneau du sous-arbre déplacé recoupe, dans le même évènement
     * non archivé, un créneau « occupe tout l'emplacement » d'un nouvel ancêtre.
     *
     * @param list<Location> $moved        l'emplacement déplacé et ses descendants
     * @param list<Location> $newAncestors nouveau parent et ses ancêtres
     */
    public function overlapsAfterMove(array $moved, array $newAncestors, LocationTree $tree): Blockers
    {
        $blockers = new Blockers();
        if ([] === $moved || [] === $newAncestors) {
            return $blockers;
        }

        $slots = fn (array $locations, bool $exclusiveOnly): array => $this->em->createQueryBuilder()->select('s', 'ev')->from(TimeSlot::class, 's')->join('s.event', 'ev')
            ->where('s.location IN (:locations)')->andWhere('ev.status <> :archived')->andWhere($exclusiveOnly ? 's.exclusive = true' : '1 = 1')
            ->setParameter('locations', $locations)->setParameter('archived', EventStatus::Archived)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('s.id', 'ASC')->getQuery()->getResult();

        /** @var list<TimeSlot> $movedSlots */
        $movedSlots = $slots($moved, false);
        /** @var list<TimeSlot> $ancestorSlots */
        $ancestorSlots = [] === $movedSlots ? [] : $slots($newAncestors, true);

        $seen = [];
        foreach ($movedSlots as $slot) {
            foreach ($ancestorSlots as $other) {
                if (!$slot->event->id->equals($other->event->id) || !self::intersects($slot->startsAt, $slot->endsAt, $other->startsAt, $other->endsAt)) {
                    continue;
                }
                foreach ([$slot, $other] as $conflicting) {
                    $key = $conflicting->id->toRfc4122();
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    if ($this->events->canReadDetails($conflicting->event)) {
                        $blockers->add('time_slot', 'time_slot', $key, \sprintf('%s — %s : %s', $conflicting->event->name, $tree->fullName($conflicting->location), self::period($conflicting->event, $conflicting->startsAt, $conflicting->endsAt)));
                    } else {
                        $blockers->hide();
                    }
                }
            }
        }

        return $blockers;
    }

    /**
     * Deux périodes se recoupent ; des périodes adjacentes (fin = début) ne se recoupent pas.
     */
    public static function intersects(\DateTimeImmutable $aStart, \DateTimeImmutable $aEnd, \DateTimeImmutable $bStart, \DateTimeImmutable $bEnd): bool
    {
        return $aStart < $bEnd && $bStart < $aEnd;
    }

    private static function period(Event $event, \DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        $zone = new \DateTimeZone($event->timezone);

        return \sprintf('%s–%s', $start->setTimezone($zone)->format('Y-m-d H:i'), $end->setTimezone($zone)->format('H:i'));
    }
}
