<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Domain\Schedule\CsvCell;
use App\Domain\Volunteer\AssignmentTransitions;
use App\Domain\Volunteer\Audit\Ref\Event as EventRef;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Entity\VolunteerShift;
use App\Security\Audit\AuditLogger;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\CurrentSession;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exports CSV du bénévolat (BENO-12) : limités par compte (SEC-09), journalisés (SEC-12), cellules
 * neutralisées contre l'injection de formules (SEC-08), jamais mis en cache hors ligne (SEC-15).
 * Les notes internes n'y figurent pas : elles restent dans la fiche.
 */
final readonly class VolunteerExports
{
    public function __construct(
        private EntityManagerInterface $em,
        private VolunteerReader $reader,
        private VolunteerView $view,
        private CurrentSession $session,
        private RateLimitGuard $rateLimit,
        private AuditLogger $audit,
    ) {
    }

    public function volunteers(Event $event): Response
    {
        $this->consume();
        $volunteers = $this->em->getRepository(Volunteer::class)->findBy(['event' => $event], ['name' => 'ASC', 'id' => 'ASC']);
        $availabilities = $this->reader->availabilities($volunteers);
        $wishes = $this->reader->wishes($volunteers);
        $assignments = $this->reader->assignments($volunteers);

        $csv = CsvCell::line(['name', 'status', 'origin', 'email', 'phone', 'skills', 'availabilities', 'availability_comment', 'anywhere', 'wishes', 'message', 'assignments', 'planned_hours', 'done_hours']);
        foreach ($volunteers as $volunteer) {
            $id = $volunteer->id->toRfc4122();
            $own = $assignments[$id] ?? [];
            [$planned, $done] = VolunteerView::hours($own);
            $csv .= CsvCell::line([
                $volunteer->name,
                $volunteer->status->value,
                $volunteer->origin->value,
                VolunteerView::email($volunteer),
                $volunteer->phone,
                $volunteer->skills,
                implode(' | ', array_map(static fn (VolunteerAvailability $a): string => VolunteerView::when($a->startsAt, $a->endsAt, $event), $availabilities[$id] ?? [])),
                $volunteer->availabilityComment,
                $volunteer->anywhere ? 'yes' : 'no',
                implode(' | ', array_map(static fn (ShiftWish $w): string => \sprintf('%s %s (%s)', $w->post->name, VolunteerView::when($w->startsAt, $w->endsAt, $event), $w->status->value), $wishes[$id] ?? [])),
                $volunteer->message,
                \count(array_filter($own, static fn (ShiftAssignment $a): bool => AssignmentTransitions::isActive($a->status))),
                self::decimal($planned),
                self::decimal($done),
            ]);
        }

        return $this->respond($event, 'benevoles', $csv, 'volunteer.sheets.exported', ['volunteers' => \count($volunteers)]);
    }

    /**
     * Planning : une ligne par affectation, triée par personne ou par poste. Par poste, un créneau
     * sans personne garde une ligne, pour que les trous se voient.
     */
    public function planning(Event $event, string $groupBy): Response
    {
        $this->consume();
        $shifts = $this->reader->shiftsOf($this->reader->posts($event));
        /** @var list<ShiftAssignment> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT a, v FROM %s a JOIN a.volunteer v JOIN a.shift s WHERE s.event = :event AND a.status IN (:expected) ORDER BY v.name ASC, v.id ASC, s.startsAt ASC, a.id ASC', ShiftAssignment::class))
            ->setParameters(['event' => $event, 'expected' => AssignmentTransitions::EXPECTED])->getResult();

        $lines = [];
        if ('volunteer' === $groupBy) {
            $header = ['volunteer', 'day', 'start', 'end', 'post', 'team', 'location', 'status', 'arrived_at', 'left_at'];
            foreach ($rows as $row) {
                [$day, $start, $end] = self::times($row->shift);
                $lines[] = [$row->volunteer->name, $day, $start, $end, $row->shift->post->name, $row->shift->post->team?->name, $this->view->place($row->shift->post), $row->status->value, self::time($row->arrivedAt, $event), self::time($row->leftAt, $event)];
            }
        } else {
            $header = ['team', 'post', 'location', 'day', 'start', 'end', 'minimum', 'maximum', 'volunteer', 'status', 'arrived_at', 'left_at'];
            $byShift = [];
            foreach ($rows as $row) {
                $byShift[$row->shift->id->toRfc4122()][] = $row;
            }
            $order = array_flip(array_map(static fn (\App\Entity\VolunteerPost $p): string => $p->id->toRfc4122(), $this->reader->posts($event)));
            usort($shifts, static fn (VolunteerShift $a, VolunteerShift $b): int => [$order[$a->post->id->toRfc4122()] ?? 0, $a->startsAt] <=> [$order[$b->post->id->toRfc4122()] ?? 0, $b->startsAt]);
            foreach ($shifts as $shift) {
                [$day, $start, $end] = self::times($shift);
                $common = [$shift->post->team?->name, $shift->post->name, $this->view->place($shift->post), $day, $start, $end, $shift->minVolunteers, $shift->maxVolunteers];
                foreach ($byShift[$shift->id->toRfc4122()] ?? [null] as $row) {
                    $lines[] = [...$common, $row?->volunteer->name, $row?->status->value, self::time($row?->arrivedAt, $event), self::time($row?->leftAt, $event)];
                }
            }
        }

        return $this->respond($event, 'planning-benevole', CsvCell::line($header).implode('', array_map(CsvCell::line(...), $lines)), 'volunteer.planning.exported', ['groupBy' => $groupBy, 'lines' => \count($lines)]);
    }

    private function consume(): void
    {
        $this->rateLimit->consume('export_account', $this->rateLimit->accountKey($this->session->requireUser()));
    }

    /**
     * @param array<string, int|string> $data
     */
    private function respond(Event $event, string $name, string $csv, string $action, array $data): Response
    {
        $ref = new EventRef($event->id);
        $this->audit->log($action, $ref, $data, $ref);

        return new Response("\u{FEFF}".$csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => \sprintf('attachment; filename="%s-%s.csv"', $name, preg_replace('/[^a-z0-9-]+/', '-', $event->slug)),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Offline-Cache' => 'deny',
        ]);
    }

    /**
     * @return array{string, string, string}
     */
    private static function times(VolunteerShift $shift): array
    {
        $start = VolunteerView::local($shift->startsAt, $shift->event);
        $end = VolunteerView::local($shift->endsAt, $shift->event);

        return [$start->format('Y-m-d'), $start->format('H:i'), $end->format($start->format('Y-m-d') === $end->format('Y-m-d') ? 'H:i' : 'Y-m-d H:i')];
    }

    private static function time(?\DateTimeImmutable $instant, Event $event): ?string
    {
        return null === $instant ? null : VolunteerView::local($instant, $event)->format('Y-m-d H:i');
    }

    private static function decimal(float $hours): string
    {
        return number_format($hours, 2, '.', '');
    }
}
