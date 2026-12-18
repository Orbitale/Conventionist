<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Tests\Concurrency\Task\ShiftTask;
use PHPUnit\Framework\Attributes\Group;

/**
 * SEC-14, BENO-R3 : jamais plus de bénévoles que le maximum, jamais une personne sur deux créneaux
 * qui se recoupent, même quand tout arrive au même instant.
 */
#[Group('concurrency')]
#[Group('shift-capacity')]
final class ShiftCapacityTest extends ConcurrencyTestCase
{
    private const int ROUNDS = 5;

    private Event $event;
    private VolunteerPost $post;

    protected function setUp(): void
    {
        parent::setUp();
        $now = new \DateTimeImmutable('2027-03-20 10:00:00', new \DateTimeZone('UTC'));
        $venue = new Venue('Halle', '1 rue du Test', $now);
        $this->event = new Event($venue, 'Festival', 'festival', new \DateTimeImmutable('2037-04-19T10:00:00+02:00'), new \DateTimeImmutable('2037-04-21T18:00:00+02:00'), 'Europe/Paris', $now);
        $this->post = new VolunteerPost($this->event, 'Accueil');
        foreach ([$venue, $this->event, $this->post] as $object) {
            $this->em()->persist($object);
        }
        $this->em()->flush();
    }

    private function shift(string $from, string $to, ?int $maximum): string
    {
        $shift = new VolunteerShift($this->em()->find(VolunteerPost::class, $this->post->id) ?? throw new \LogicException(), $this->em()->find(Event::class, $this->event->id) ?? throw new \LogicException(), self::at($from), self::at($to));
        $shift->maxVolunteers = $maximum;
        $this->em()->persist($shift);
        $this->em()->flush();

        return $shift->id->toRfc4122();
    }

    private function volunteer(): string
    {
        $volunteer = new Volunteer($this->em()->find(Event::class, $this->event->id) ?? throw new \LogicException(), 'Bénévole', VolunteerStatus::Accepted, VolunteerOrigin::Manager, 'fr', $this->event->createdAt);
        $this->em()->persist($volunteer);
        $this->em()->flush();

        return $volunteer->id->toRfc4122();
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2037-04-19T'.$time.':00+02:00');
    }

    /**
     * @return array{class-string<ConcurrentTask>, array<string, scalar|null>}
     */
    private static function assign(string $shift, string $volunteer, bool $selfService = false): array
    {
        return [ShiftTask::class, ['action' => 'assign', 'shift' => $shift, 'volunteer' => $volunteer, 'selfService' => $selfService]];
    }

    /**
     * @param list<array<string, scalar|null>> $results
     */
    private static function context(int $round, array $results): string
    {
        return \sprintf('Tour %d : %s', $round, json_encode($results, \JSON_THROW_ON_ERROR));
    }

    public function testLastPlaceIsGivenOnce(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $shift = $this->shift('14:00', '16:00', 2);
            $results = $this->race([
                self::assign($shift, $this->volunteer()),
                self::assign($shift, $this->volunteer(), true),
                self::assign($shift, $this->volunteer()),
                self::assign($shift, $this->volunteer(), true),
            ]);
            self::assertCount(2, self::succeeded($results), self::context($round, $results));
            self::assertSame(['shift_full', 'shift_full'], self::refusals($results), self::context($round, $results));
            self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM shift_assignment WHERE shift_id = :shift', ['shift' => $shift]));
        }
    }

    public function testOnePersonIsNeverInTwoPlaces(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $volunteer = $this->volunteer();
            $results = $this->race([
                self::assign($this->shift('14:00', '16:00', null), $volunteer),
                self::assign($this->shift('15:00', '17:00', null), $volunteer),
                self::assign($this->shift('14:30', '15:30', null), $volunteer, true),
                self::assign($this->shift('17:00', '18:00', null), $volunteer),   // adjacent
            ]);
            self::assertCount(2, self::succeeded($results), self::context($round, $results));
            self::assertArrayHasKey('assignment', $results[3], self::context($round, $results));
            self::assertSame(['assignment_overlap', 'assignment_overlap'], self::refusals($results), self::context($round, $results));
        }
    }

    public function testMovingAShiftAndAssigningCannotCreateAnOverlap(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $volunteer = $this->volunteer();
            $moved = $this->shift('10:00', '12:00', null);
            $target = $this->shift('14:00', '16:00', null);
            $this->race([self::assign($moved, $volunteer)]);

            $results = $this->race([
                [ShiftTask::class, ['action' => 'reschedule', 'shift' => $moved, 'from' => self::at('15:00')->format(\DATE_ATOM), 'to' => self::at('17:00')->format(\DATE_ATOM)]],
                self::assign($target, $volunteer),
            ]);
            self::assertCount(1, self::succeeded($results), self::context($round, $results));
            self::assertSame(['assignment_overlap'], self::refusals($results), self::context($round, $results));
        }
    }
}
