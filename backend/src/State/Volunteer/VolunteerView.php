<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\ApiResource\Common\TimeRange;
use App\ApiResource\Volunteer\MyAssignment;
use App\ApiResource\Volunteer\MyVolunteering;
use App\ApiResource\Volunteer\MyVolunteerRequest;
use App\ApiResource\Volunteer\SessionVolunteerForHost;
use App\ApiResource\Volunteer\ShiftAssignmentView;
use App\ApiResource\Volunteer\ShiftWishView;
use App\ApiResource\Volunteer\TeamLeadName;
use App\ApiResource\Volunteer\VolunteerAssignmentView;
use App\ApiResource\Volunteer\VolunteerForLead;
use App\ApiResource\Volunteer\VolunteerForManager;
use App\ApiResource\Volunteer\VolunteeringByLink;
use App\ApiResource\Volunteer\VolunteerPostView;
use App\ApiResource\Volunteer\VolunteerRequestForManager;
use App\ApiResource\Volunteer\VolunteerShiftView;
use App\ApiResource\Volunteer\VolunteerTeamView;
use App\ApiResource\Volunteer\VolunteerWishView;
use App\Domain\Event\EventLifecycle;
use App\Domain\Event\ShiftStaffing;
use App\Domain\Volunteer\AssignmentTransitions;
use App\Domain\Volunteer\Coverage;
use App\Domain\Volunteer\Period;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerRequest;
use App\Entity\VolunteerShift;
use App\Entity\VolunteerTeam;
use App\State\Schedule\ScheduleReader;

/**
 * Sorties du bénévolat : une méthode par audience (SEC-05). Tous les instants sont rendus dans le
 * fuseau de l'évènement.
 */
final readonly class VolunteerView
{
    public function __construct(private VolunteerReader $reader, private ScheduleReader $schedule)
    {
    }

    public static function local(\DateTimeImmutable $instant, Event $event): \DateTimeImmutable
    {
        return $instant->setTimezone(new \DateTimeZone($event->timezone));
    }

    public static function when(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, Event $event): string
    {
        $start = self::local($startsAt, $event);
        $end = self::local($endsAt, $event);

        return $start->format('Y-m-d H:i').'–'.$end->format($start->format('Y-m-d') === $end->format('Y-m-d') ? 'H:i' : 'Y-m-d H:i');
    }

    /** Adresse de la personne : celle de son compte s'il est rattaché, sinon celle de la fiche. */
    public static function email(Volunteer $volunteer): ?string
    {
        return $volunteer->user?->getEmail() ?? $volunteer->emailCanonical;
    }

    // ---- Équipes, postes, créneaux ----

    /**
     * @param list<VolunteerTeam> $teams
     * @param bool                $withLeads faux pour un responsable (Q-b10 : liste vide)
     *
     * @return list<VolunteerTeamView>
     */
    public function teams(array $teams, bool $withLeads): array
    {
        $counts = $this->reader->postCounts($teams);
        $leads = $withLeads ? $this->reader->leads($teams) : [];

        return array_map(static fn (VolunteerTeam $team): VolunteerTeamView => new VolunteerTeamView(
            id: $team->id,
            eventId: $team->event->id,
            name: $team->name,
            color: $team->color,
            leads: array_map(static fn (\App\Entity\TeamLead $lead): TeamLeadName => new TeamLeadName($lead->id, $lead->user->getDisplayName()), $leads[$team->id->toRfc4122()] ?? []),
            postCount: $counts[$team->id->toRfc4122()] ?? 0,
            version: $team->version,
            description: $team->description,
        ), $teams);
    }

    /**
     * @param list<VolunteerPost> $posts
     *
     * @return list<VolunteerPostView>
     */
    public function posts(array $posts): array
    {
        $counts = $this->reader->shiftCounts($posts);

        return array_map(fn (VolunteerPost $post): VolunteerPostView => new VolunteerPostView(
            id: $post->id,
            eventId: $post->event->id,
            name: $post->name,
            public: $post->public,
            position: $post->position,
            shiftCount: $counts[$post->id->toRfc4122()] ?? 0,
            version: $post->version,
            teamId: $post->team?->id,
            publicDescription: $post->publicDescription,
            instructions: $post->instructions,
            desiredSkills: $post->desiredSkills,
            locationId: $post->location?->id,
            locationFullName: null === $post->location ? null : $this->schedule->fullName($post->location),
            freeLocation: $post->freeLocation,
        ), $posts);
    }

    /** Emplacement en clair : nom complet, ou lieu en texte libre (BENO-R1). */
    public function place(VolunteerPost $post): ?string
    {
        return null === $post->location ? $post->freeLocation : $this->schedule->fullName($post->location);
    }

    /**
     * @param list<VolunteerShift> $shifts
     *
     * @return list<VolunteerShiftView>
     */
    public function shifts(array $shifts): array
    {
        $filled = $this->reader->filled($shifts);

        return array_map(static function (VolunteerShift $shift) use ($filled): VolunteerShiftView {
            $assigned = $filled[$shift->id->toRfc4122()] ?? 0;

            return new VolunteerShiftView(
                id: $shift->id,
                postId: $shift->post->id,
                postName: $shift->post->name,
                startsAt: self::local($shift->startsAt, $shift->event),
                endsAt: self::local($shift->endsAt, $shift->event),
                minVolunteers: $shift->minVolunteers,
                selfService: $shift->selfService,
                filled: $assigned,
                missing: ShiftStaffing::missing($shift->minVolunteers, $assigned),
                coverage: Coverage::status($shift->minVolunteers, $shift->maxVolunteers, $assigned),
                version: $shift->version,
                teamId: $shift->post->team?->id,
                maxVolunteers: $shift->maxVolunteers,
                sessionId: $shift->session?->id,
                sessionTitle: $shift->session?->title,
            );
        }, $shifts);
    }

    // ---- Souhaits, affectations, demandes ----

    public function wish(ShiftWish $wish): ShiftWishView
    {
        $event = $wish->volunteer->event;

        return new ShiftWishView(
            id: $wish->id,
            volunteerId: $wish->volunteer->id,
            volunteerName: $wish->volunteer->name,
            postId: $wish->post->id,
            postName: $wish->post->name,
            startsAt: self::local($wish->startsAt, $event),
            endsAt: self::local($wish->endsAt, $event),
            status: $wish->status,
            createdAt: self::local($wish->createdAt, $event),
            shiftId: $wish->shift?->id,
            comment: $wish->comment,
        );
    }

    public function assignment(ShiftAssignment $assignment): ShiftAssignmentView
    {
        $shift = $assignment->shift;

        return new ShiftAssignmentView(
            id: $assignment->id,
            shiftId: $shift->id,
            postId: $shift->post->id,
            postName: $shift->post->name,
            volunteerId: $assignment->volunteer->id,
            volunteerName: $assignment->volunteer->name,
            startsAt: self::local($shift->startsAt, $shift->event),
            endsAt: self::local($shift->endsAt, $shift->event),
            status: $assignment->status,
            origin: $assignment->origin,
            hostDeclared: $assignment->hostDeclared,
            version: $assignment->version,
            teamId: $shift->post->team?->id,
            arrivedAt: self::optional($assignment->arrivedAt, $shift->event),
            leftAt: self::optional($assignment->leftAt, $shift->event),
        );
    }

    /** Nom seulement : l'animateur ne voit ni coordonnées ni fiche (PROP-11, annexe B). */
    public function forHost(ShiftAssignment $assignment): SessionVolunteerForHost
    {
        $shift = $assignment->shift;

        return new SessionVolunteerForHost(
            id: $assignment->id,
            name: $assignment->volunteer->name,
            postName: $shift->post->name,
            startsAt: self::local($shift->startsAt, $shift->event),
            endsAt: self::local($shift->endsAt, $shift->event),
            status: $assignment->status,
            arrivedAt: self::optional($assignment->arrivedAt, $shift->event),
            leftAt: self::optional($assignment->leftAt, $shift->event),
        );
    }

    public function myRequest(VolunteerRequest $request): MyVolunteerRequest
    {
        return new MyVolunteerRequest(
            id: $request->id,
            sessionId: $request->session->id,
            count: $request->requestedCount,
            status: $request->status,
            createdAt: self::local($request->createdAt, $request->session->event),
            instructions: $request->instructions,
            decisionMessage: $request->decisionMessage,
        );
    }

    public function request(VolunteerRequest $request): VolunteerRequestForManager
    {
        $session = $request->session;

        return new VolunteerRequestForManager(
            id: $request->id,
            sessionId: $session->id,
            sessionTitle: $session->title,
            startsAt: self::local($session->startsAt, $session->event),
            endsAt: self::local($session->endsAt, $session->event),
            count: $request->requestedCount,
            requestedByName: $request->requestedBy?->getDisplayName() ?? User::DELETED_DISPLAY_NAME,
            status: $request->status,
            createdAt: self::local($request->createdAt, $session->event),
            instructions: $request->instructions,
            shiftId: $request->shift?->id,
        );
    }

    // ---- Fiches ----

    /**
     * Fiches complètes (GE, SA). Les notes internes ne sont jamais rendues à la personne qu'elles
     * concernent, même gestionnaire ou super-administratrice (BENO-09, Q-b12).
     *
     * @param list<Volunteer> $volunteers
     *
     * @return list<VolunteerForManager>
     */
    public function forManager(array $volunteers, User $viewer): array
    {
        $availabilities = $this->reader->availabilities($volunteers);
        $wishes = $this->reader->wishes($volunteers);
        $assignments = $this->reader->assignments($volunteers);

        return array_map(static function (Volunteer $volunteer) use ($availabilities, $wishes, $assignments, $viewer): VolunteerForManager {
            $id = $volunteer->id->toRfc4122();
            $event = $volunteer->event;
            [$planned, $done] = self::hours($assignments[$id] ?? []);

            return new VolunteerForManager(
                id: $volunteer->id,
                eventId: $event->id,
                name: $volunteer->name,
                availabilities: self::ranges($availabilities[$id] ?? [], $event),
                anywhere: $volunteer->anywhere,
                status: $volunteer->status,
                origin: $volunteer->origin,
                deletionRequested: null !== $volunteer->deletionRequestedAt,
                wishes: self::wishViews($wishes[$id] ?? [], $event),
                assignments: self::assignmentViews($assignments[$id] ?? [], $event),
                plannedHours: $planned,
                doneHours: $done,
                createdAt: self::local($volunteer->createdAt, $event),
                version: $volunteer->version,
                userId: $volunteer->user?->getId(),
                email: self::email($volunteer),
                phone: $volunteer->phone,
                skills: $volunteer->skills,
                message: $volunteer->message,
                availabilityComment: $volunteer->availabilityComment,
                internalNotes: self::isOwn($volunteer, $viewer) ? null : $volunteer->internalNotes,
            );
        }, $volunteers);
    }

    public static function isOwn(Volunteer $volunteer, User $viewer): bool
    {
        return true === $volunteer->user?->getId()->equals($viewer->getId());
    }

    /**
     * Bénévoles acceptés, pour un responsable d'équipe : ni coordonnées ni notes ; souhaits limités
     * aux postes de ses équipes (BENO-09).
     *
     * @param list<Volunteer>          $volunteers
     * @param list<VolunteerTeam>|null $teams      périmètre du demandeur, nul = gestionnaire
     * @param array<string, true>      $readable   fiches dont il peut lire les coordonnées
     *
     * @return list<VolunteerForLead>
     */
    public function forLead(array $volunteers, ?array $teams, array $readable): array
    {
        $availabilities = $this->reader->availabilities($volunteers);
        $wishes = $this->reader->wishes($volunteers, $teams);
        $assignments = $this->reader->assignments($volunteers);

        return array_map(static function (Volunteer $volunteer) use ($availabilities, $wishes, $assignments, $teams, $readable): VolunteerForLead {
            $id = $volunteer->id->toRfc4122();

            return new VolunteerForLead(
                id: $volunteer->id,
                name: $volunteer->name,
                availabilities: self::ranges($availabilities[$id] ?? [], $volunteer->event),
                assignments: self::assignmentViews($assignments[$id] ?? [], $volunteer->event),
                wishes: self::wishViews($wishes[$id] ?? [], $volunteer->event),
                contactReadable: null === $teams || isset($readable[$id]),
                skills: $volunteer->skills,
                availabilityComment: $volunteer->availabilityComment,
            );
        }, $volunteers);
    }

    /**
     * « Mon bénévolat » (BEN-04), lisible quel que soit l'état de l'évènement (SEC-25).
     *
     * @param list<Volunteer> $volunteers
     *
     * @return list<MyVolunteering>
     */
    public function mine(array $volunteers): array
    {
        $availabilities = $this->reader->availabilities($volunteers);
        $wishes = $this->reader->wishes($volunteers);
        $assignments = $this->reader->assignments($volunteers);

        return array_map(function (Volunteer $volunteer) use ($availabilities, $wishes, $assignments): MyVolunteering {
            $id = $volunteer->id->toRfc4122();
            $event = $volunteer->event;
            [$planned, $done] = self::hours($assignments[$id] ?? []);

            return new MyVolunteering(
                id: $volunteer->id,
                eventId: $event->id,
                eventName: $event->name,
                eventSlug: $event->slug,
                eventAvailable: EventLifecycle::isPublic($event->status),
                timezone: $event->timezone,
                status: $volunteer->status,
                name: $volunteer->name,
                availabilities: self::ranges($availabilities[$id] ?? [], $event),
                anywhere: $volunteer->anywhere,
                wishes: self::wishViews($wishes[$id] ?? [], $event),
                assignments: array_map($this->myAssignment(...), $assignments[$id] ?? []),
                plannedHours: $planned,
                doneHours: $done,
                version: $volunteer->version,
                ownEmail: self::email($volunteer),
                ownPhone: $volunteer->phone,
                skills: $volunteer->skills,
                message: $volunteer->message,
                availabilityComment: $volunteer->availabilityComment,
                decisionMessage: $volunteer->decisionMessage,
            );
        }, $volunteers);
    }

    public function byLink(Volunteer $volunteer, SignedLinkPurpose $purpose): VolunteeringByLink
    {
        $mine = $this->mine([$volunteer])[0];

        return new VolunteeringByLink(
            purpose: $purpose,
            eventName: $mine->eventName,
            eventSlug: $mine->eventSlug,
            timezone: $mine->timezone,
            status: $mine->status,
            origin: $volunteer->origin,
            name: $mine->name,
            availabilities: $mine->availabilities,
            anywhere: $mine->anywhere,
            wishes: $mine->wishes,
            assignments: $mine->assignments,
            plannedHours: $mine->plannedHours,
            doneHours: $mine->doneHours,
            ownEmail: $mine->ownEmail,
            ownPhone: $mine->ownPhone,
            skills: $mine->skills,
            message: $mine->message,
            availabilityComment: $mine->availabilityComment,
            decisionMessage: $mine->decisionMessage,
            confirmBefore: self::optional($volunteer->confirmBefore, $volunteer->event),
        );
    }

    /**
     * Les consignes ne sont lues que par qui est **affecté** au poste (BENO-R4) : elles
     * disparaissent après un désistement ou un retrait (Q-b17).
     */
    public function myAssignment(ShiftAssignment $assignment): MyAssignment
    {
        $shift = $assignment->shift;

        return new MyAssignment(
            id: $assignment->id,
            shiftId: $shift->id,
            postName: $shift->post->name,
            startsAt: self::local($shift->startsAt, $shift->event),
            endsAt: self::local($shift->endsAt, $shift->event),
            status: $assignment->status,
            instructions: AssignmentTransitions::isActive($assignment->status) ? $shift->post->instructions : null,
            locationId: $shift->post->location?->id,
            locationFullName: $this->place($shift->post),
            arrivedAt: self::optional($assignment->arrivedAt, $shift->event),
            leftAt: self::optional($assignment->leftAt, $shift->event),
        );
    }

    /**
     * Heures prévues (durée des créneaux des affectations actives) et faites (de l'arrivée au départ
     * pointés).
     *
     * @param list<ShiftAssignment> $assignments
     *
     * @return array{float, float}
     */
    public static function hours(array $assignments): array
    {
        $planned = [];
        $done = [];
        foreach ($assignments as $assignment) {
            if (AssignmentTransitions::isActive($assignment->status)) {
                $planned[] = [$assignment->shift->startsAt, $assignment->shift->endsAt];
            }
            if (AssignmentStatus::Done === $assignment->status) {
                $done[] = [$assignment->arrivedAt ?? $assignment->shift->startsAt, $assignment->leftAt ?? $assignment->shift->endsAt];
            }
        }

        return [Period::hours($planned), Period::hours($done)];
    }

    /**
     * @param list<VolunteerAvailability> $rows
     *
     * @return list<TimeRange>
     */
    private static function ranges(array $rows, Event $event): array
    {
        return array_map(static fn (VolunteerAvailability $row): TimeRange => new TimeRange(self::local($row->startsAt, $event), self::local($row->endsAt, $event)), $rows);
    }

    /**
     * @param list<ShiftWish> $wishes
     *
     * @return list<VolunteerWishView>
     */
    private static function wishViews(array $wishes, Event $event): array
    {
        return array_map(static fn (ShiftWish $wish): VolunteerWishView => new VolunteerWishView(
            id: $wish->id,
            postId: $wish->post->id,
            postName: $wish->post->name,
            startsAt: self::local($wish->startsAt, $event),
            endsAt: self::local($wish->endsAt, $event),
            status: $wish->status,
            shiftId: $wish->shift?->id,
            comment: $wish->comment,
        ), $wishes);
    }

    /**
     * @param list<ShiftAssignment> $assignments
     *
     * @return list<VolunteerAssignmentView>
     */
    private static function assignmentViews(array $assignments, Event $event): array
    {
        return array_map(static fn (ShiftAssignment $assignment): VolunteerAssignmentView => new VolunteerAssignmentView(
            id: $assignment->id,
            shiftId: $assignment->shift->id,
            postId: $assignment->shift->post->id,
            postName: $assignment->shift->post->name,
            startsAt: self::local($assignment->shift->startsAt, $event),
            endsAt: self::local($assignment->shift->endsAt, $event),
            status: $assignment->status,
            origin: $assignment->origin,
            arrivedAt: self::optional($assignment->arrivedAt, $event),
            leftAt: self::optional($assignment->leftAt, $event),
        ), $assignments);
    }

    private static function optional(?\DateTimeImmutable $instant, Event $event): ?\DateTimeImmutable
    {
        return null === $instant ? null : self::local($instant, $event);
    }
}
