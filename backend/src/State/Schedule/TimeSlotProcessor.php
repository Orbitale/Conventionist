<?php

declare(strict_types=1);

namespace App\State\Schedule;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Schedule\CreateTimeSlotBatchInput;
use App\ApiResource\Schedule\CreateTimeSlotInput;
use App\ApiResource\Schedule\PlannedSlot;
use App\ApiResource\Schedule\TimeSlotBatch;
use App\ApiResource\Schedule\TimeSlotForManager;
use App\ApiResource\Schedule\UpdateTimeSlotInput;
use App\Domain\Schedule\OverlapRule;
use App\Domain\Schedule\SlotSeries;
use App\Domain\Schedule\SlotSpan;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\TimeSlot;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Écritures sur les créneaux du programme (PROG-02, PROG-03, PROG-04, PROG-10). Toute décision de
 * chevauchement est prise sous le verrou de ligne de l'évènement (SEC-14).
 *
 * @implements ProcessorInterface<mixed, TimeSlotForManager|TimeSlotBatch|null>
 */
final readonly class TimeSlotProcessor implements ProcessorInterface
{
    public const int BATCH_LIMIT = 1000;

    public function __construct(
        private EntityManagerInterface $em,
        private ScheduleReader $reader,
        private ScheduleView $view,
        private SessionPlacement $placement,
        private SessionChanges $changes,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): TimeSlotForManager|TimeSlotBatch|null
    {
        $id = Api::operationId($operation);
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();

        return Api::transaction($this->em, function () use ($id, $uuid, $data, $context): TimeSlotForManager|TimeSlotBatch|null {
            if ($data instanceof CreateTimeSlotInput) {
                return $this->create($this->em->find(Event::class, $uuid) ?? throw Api::notFound(), $data);
            }
            if ($data instanceof CreateTimeSlotBatchInput) {
                return $this->batch($this->em->find(Event::class, $uuid) ?? throw Api::notFound(), $data, Api::flag($context, 'dryRun'));
            }
            $slot = $this->em->find(TimeSlot::class, $uuid) ?? throw Api::notFound();
            if ($data instanceof UpdateTimeSlotInput) {
                return $this->update($slot, $data);
            }
            if ('deleteTimeSlot' === $id) {
                $this->delete($slot);

                return null;
            }

            throw new \LogicException(\sprintf('Opération non prise en charge : %s.', $id));
        });
    }

    private function create(Event $event, CreateTimeSlotInput $input): TimeSlotForManager
    {
        $this->placement->lock($event);
        $location = $this->placement->assertLocation($event, $this->em->find(Location::class, $input->locationId));
        $slot = $this->placement->createSlot($event, $location, $input->startsAt, $input->endsAt, $input->exclusive, $input->proposable, self::text($input->equipment));

        return $this->view->slot($slot);
    }

    /**
     * PROG-04 : emplacement, horaires, options. Si le créneau porte une séance, elle suit le
     * créneau ; ses créneaux bénévoles liés suivent les décisions de PROG-08.
     */
    private function update(TimeSlot $slot, UpdateTimeSlotInput $input): TimeSlotForManager
    {
        $this->placement->lockSlot($slot);
        Api::checkVersion($slot->version, $input->version);
        $event = $slot->event;

        $moved = !$slot->location->id->equals($input->locationId);
        $retimed = $slot->startsAt != $input->startsAt || $slot->endsAt != $input->endsAt;
        // Un emplacement désactivé reste admis tant que le créneau n'en change pas.
        $location = $this->placement->assertLocation($event, $this->em->find(Location::class, $input->locationId), $moved);
        $this->placement->assertPeriod($event, $input->startsAt, $input->endsAt);
        $this->placement->assertFree($event, $location, $input->startsAt, $input->endsAt, $input->exclusive, $slot);

        $session = $this->reader->plannedSession($slot);
        $change = null;
        if (null !== $session && ($moved || $retimed)) {
            $this->placement->assertMovable($session);
            $change = $this->changes->begin($session, $input->notify, self::text($input->reason));
            $delta = $input->startsAt->getTimestamp() - $slot->startsAt->getTimestamp();
            $change = $this->changes->withShifts($change, $input->linkedShifts, $delta);
        }

        $slot->location = $location;
        $slot->startsAt = $input->startsAt;
        $slot->endsAt = $input->endsAt;
        $slot->exclusive = $input->exclusive;
        $slot->proposable = $input->proposable;
        $slot->equipment = self::text($input->equipment);
        if (null !== $session && null !== $change) {
            $this->placement->follow($session, $slot);
        }
        $this->em->flush();
        if (null !== $change) {
            $this->changes->publish($change);
        }

        return $this->view->slot($slot);
    }

    /**
     * PROG-10 : seul un créneau vide se supprime.
     */
    private function delete(TimeSlot $slot): void
    {
        $this->placement->lockSlot($slot);
        if (null !== $this->reader->plannedSession($slot)) {
            throw ApiProblemException::conflict('slot_filled', 'Ce créneau porte une séance : annulez-la ou déplacez-la d\'abord.');
        }
        $this->em->remove($slot);
        $this->em->flush();
    }

    /**
     * PROG-03 : emplacements × jours × plage horaire × durée (+ pause). Les créneaux en conflit
     * (avec l'existant ou entre eux) ou hors des dates de l'évènement sont listés et ignorés.
     * `dryRun=true` : aperçu, rien n'est écrit.
     */
    private function batch(Event $event, CreateTimeSlotBatchInput $input, bool $dryRun): TimeSlotBatch
    {
        $this->placement->lock($event);

        $locations = [];
        foreach ($input->locationIds as $index => $locationId) {
            $location = $this->em->find(Location::class, $locationId);
            // SEC-07 : même erreur pour un emplacement d'un autre lieu, désactivé ou inconnu.
            if (null === $location || !$location->venue->id->equals($event->venue->id) || !$location->active) {
                Violations::fail([\sprintf('locationIds[%d]', $index) => 'location.unknown']);
            }
            $locations[$location->id->toRfc4122()] = $location;
        }
        try {
            $periods = SlotSeries::plan(array_values(array_unique($input->days)), $input->dayStart, $input->dayEnd, $input->durationMinutes, $input->breakMinutes, $event->timezone);
        } catch (\DomainException $e) {
            Violations::fail(SlotSeries::NONEXISTENT_TIME === $e->getMessage() ? ['dayStart' => SlotSeries::NONEXISTENT_TIME] : ['dayEnd' => SlotSeries::EMPTY_RANGE]);
        }
        if (\count($periods) * \count($locations) > self::BATCH_LIMIT) {
            Violations::fail(['days' => 'batch.too_large']);
        }

        $taken = array_map($this->reader->span(...), $this->reader->slots($event));
        $zone = new \DateTimeZone($event->timezone);
        $created = [];
        $skipped = [];
        foreach ($locations as $location) {
            $path = $this->reader->path($location);
            foreach ($periods as $index => [$startsAt, $endsAt]) {
                $planned = new PlannedSlot($location->id, $startsAt->setTimezone($zone), $endsAt->setTimezone($zone));
                $candidate = new SlotSpan(\sprintf('new-%s-%d', $location->id->toRfc4122(), $index), $path, $startsAt, $endsAt, $input->exclusive);
                if ($startsAt < $event->startsAt || $endsAt > $event->endsAt || [] !== OverlapRule::conflicts($candidate, $taken)) {
                    $skipped[] = $planned;
                    continue;
                }
                $taken[] = $candidate;
                $created[] = $planned;
                if (!$dryRun) {
                    $slot = new TimeSlot($event, $location, $startsAt, $endsAt);
                    $slot->exclusive = $input->exclusive;
                    $slot->proposable = $input->proposable;
                    $this->em->persist($slot);
                }
            }
        }
        if (!$dryRun) {
            $this->em->flush();
        }

        return new TimeSlotBatch(!$dryRun, $created, $skipped);
    }

    private static function text(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }
}
