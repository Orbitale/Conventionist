<?php

declare(strict_types=1);

namespace App\State\Proposal;

use App\ApiResource\Proposal\ProposalSuggestionInput;
use App\ApiResource\Proposal\ProposalSuggestionView;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\ProposalSuggestion;
use App\Entity\TimeSlot;
use App\Security\Http\Violations;
use App\State\Schedule\ScheduleReader;
use App\State\Schedule\SessionPlacement;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Suggestions d'une proposition (PROP-04, PROP-08) : purement indicatives. Elles ne réservent rien,
 * ne bloquent aucun créneau, et plusieurs propositions peuvent viser la même plage.
 */
final readonly class Suggestions
{
    public function __construct(private EntityManagerInterface $em, private ScheduleReader $reader, private SessionPlacement $placement)
    {
    }

    /**
     * @return list<ProposalSuggestion>
     */
    public function of(Proposal $proposal): array
    {
        return $this->em->getRepository(ProposalSuggestion::class)->findBy(['proposal' => $proposal], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * Contrôle les suggestions reçues. Un créneau d'un autre évènement, non proposable ou déjà
     * pourvu reçoit la même erreur : rien n'est révélé d'un programme non publié (SEC-07, SEC-25).
     *
     * @param array<mixed> $inputs
     * @param list<string> $kept   créneaux déjà suggérés par cette proposition : ils restent acceptés
     *
     * @return list<array{?TimeSlot, ?\DateTimeImmutable, ?\DateTimeImmutable, ?Location}>
     */
    public function check(Event $event, array $inputs, array $kept = []): array
    {
        $checked = [];
        $errors = [];
        foreach (array_values($inputs) as $index => $input) {
            if (!$input instanceof ProposalSuggestionInput) {
                continue;
            }
            $path = \sprintf('suggestions[%d]', $index);
            if (null !== $input->timeSlotId) {
                if (null !== $input->startsAt || null !== $input->endsAt || null !== $input->locationId) {
                    $errors[$path.'.timeSlotId'] = 'suggestion.ambiguous';
                    continue;
                }
                $slot = $this->em->find(TimeSlot::class, $input->timeSlotId);
                $suggestible = null !== $slot && $slot->event->id->equals($event->id)
                    && (\in_array($slot->id->toRfc4122(), $kept, true) || ($slot->proposable && null === $this->reader->plannedSession($slot)));
                if (!$suggestible) {
                    $errors[$path.'.timeSlotId'] = 'time_slot.unknown';
                    continue;
                }
                $checked[] = [$slot, null, null, null];
                continue;
            }
            if (null === $input->startsAt || null === $input->endsAt) {
                $errors[$path.(null === $input->startsAt ? '.startsAt' : '.endsAt')] = 'suggestion.range_required';
                continue;
            }
            if ($input->endsAt <= $input->startsAt) {
                $errors[$path.'.endsAt'] = 'range.invalid';
                continue;
            }
            if ($input->startsAt < $event->startsAt) {
                $errors[$path.'.startsAt'] = 'slot.outside_event';
                continue;
            }
            if ($input->endsAt > $event->endsAt) {
                $errors[$path.'.endsAt'] = 'slot.outside_event';
                continue;
            }
            $location = null === $input->locationId ? null : $this->em->find(Location::class, $input->locationId);
            if (null !== $input->locationId && (null === $location || !$location->active || !$location->venue->id->equals($event->venue->id))) {
                $errors[$path.'.locationId'] = 'location.unknown';
                continue;
            }
            $checked[] = [null, $input->startsAt, $input->endsAt, $location];
        }
        if ([] !== $errors) {
            Violations::fail($errors);
        }

        return $checked;
    }

    /**
     * @param list<array{?TimeSlot, ?\DateTimeImmutable, ?\DateTimeImmutable, ?Location}> $checked
     */
    public function replace(Proposal $proposal, array $checked): void
    {
        foreach ($this->of($proposal) as $suggestion) {
            $this->em->remove($suggestion);
        }
        foreach ($checked as $position => [$slot, $startsAt, $endsAt, $location]) {
            $suggestion = new ProposalSuggestion($proposal);
            $suggestion->timeSlot = $slot;
            $suggestion->startsAt = $startsAt;
            $suggestion->endsAt = $endsAt;
            $suggestion->preferredLocation = $location;
            $suggestion->position = $position;
            $this->em->persist($suggestion);
        }
        $this->em->flush();
    }

    /**
     * @param bool $manager l'indication de conflit ne sort que pour un gestionnaire (PROP-07) : elle
     *                      révélerait à l'animateur l'occupation d'un programme non publié
     *
     * @return list<ProposalSuggestionView>
     */
    public function views(Proposal $proposal, bool $manager): array
    {
        $event = $proposal->event;
        $zone = new \DateTimeZone($event->timezone);
        $views = [];
        foreach ($this->of($proposal) as $suggestion) {
            $slot = $suggestion->timeSlot;
            $startsAt = $slot->startsAt ?? $suggestion->startsAt;
            $endsAt = $slot->endsAt ?? $suggestion->endsAt;
            if (null === $startsAt || null === $endsAt) {
                continue;
            }
            $location = $slot->location ?? $suggestion->preferredLocation;
            $views[] = new ProposalSuggestionView(
                startsAt: $startsAt->setTimezone($zone),
                endsAt: $endsAt->setTimezone($zone),
                timeSlotId: $slot?->id,
                locationId: $location?->id,
                locationFullName: null === $location ? null : $this->reader->fullName($location),
                conflict: $manager ? $this->conflicts($event, $slot, $location, $startsAt, $endsAt) : null,
            );
        }

        return $views;
    }

    /**
     * Un créneau suggéré est en conflit s'il est déjà pourvu ; une plage libre, si elle recoupe un
     * créneau existant de l'emplacement souhaité. Sans emplacement, rien ne peut être en conflit.
     */
    private function conflicts(Event $event, ?TimeSlot $slot, ?Location $location, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): bool
    {
        if (null !== $slot) {
            return null !== $this->reader->plannedSession($slot);
        }

        return null !== $location && [] !== $this->placement->conflicts($event, $location, $startsAt, $endsAt, true);
    }
}
