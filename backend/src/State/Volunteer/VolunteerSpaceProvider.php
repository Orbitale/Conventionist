<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Volunteer\MyVolunteering;
use App\ApiResource\Volunteer\PublicShift;
use App\ApiResource\Volunteer\PublicVolunteerPost;
use App\ApiResource\Volunteer\SelfServiceShift;
use App\Domain\Event\EventLifecycle;
use App\Domain\Volunteer\AssignmentTransitions;
use App\Domain\Volunteer\Coverage;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Security\Http\ApiProblemException;
use App\Security\Session\CurrentSession;
use App\State\Common\Pages;
use App\State\Common\SubjectProvider;
use App\State\Event\Api;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Lectures de la **personne** : « mon bénévolat », libre-service, formulaire public ; et, pour les
 * écritures par lien signé, vérification du lien et de sa cible **avant** la lecture de la charge
 * (SEC-02 : même refus que la charge soit valide ou non).
 *
 * @implements ProviderInterface<object>
 */
final readonly class VolunteerSpaceProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerReader $reader,
        private VolunteerView $view,
        private VolunteerLinks $links,
        private Pages $pages,
        private CurrentSession $session,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return object|array<mixed>|null
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        return match (Api::operationId($operation)) {
            'listMyVolunteering' => $this->mine($operation, $context),
            'getMyVolunteering' => $this->view->mine([$this->subjects->require(Volunteer::class, $uriVariables)])[0],
            'listSelfServiceShifts' => $this->pages->ofList($this->selfService($this->subjects->require(Volunteer::class, $uriVariables)), $operation, $context),
            'listPublicVolunteerPosts' => $this->publicPosts($this->publicEvent($uriVariables['slug'] ?? null)),
            'applyAsVolunteer' => $this->publicEvent($uriVariables['slug'] ?? null),
            'confirmVolunteeringByLink' => $this->confirmable($context),
            'withdrawShiftWishByLink' => $this->linkTarget($context, ShiftWish::class),
            'resignShiftAssignmentByLink' => $this->linkTarget($context, ShiftAssignment::class),
            'attachVolunteeringByLink' => $this->attachable($context),
            default => $this->subjects->provide($operation, $uriVariables, $context),
        };
    }

    /**
     * SEC-25 : formulaire public d'un évènement publié ; sinon 404.
     */
    public function publicEvent(mixed $slug): Event
    {
        $event = \is_string($slug) && '' !== $slug ? $this->em->getRepository(Event::class)->findOneBy(['slug' => $slug, 'status' => EventStatus::Published]) : null;

        return $event ?? throw Api::notFound();
    }

    public function applicationsOpen(Event $event): bool
    {
        return EventLifecycle::isOpenUntil($event->volunteerApplicationsOpen, $event->volunteerApplicationsDeadline, $event->endsAt, $this->clock->now());
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return TraversablePaginator<MyVolunteering>
     */
    private function mine(Operation $operation, array $context): TraversablePaginator
    {
        $qb = $this->em->createQueryBuilder()->select('v', 'e')->from(Volunteer::class, 'v')->join('v.event', 'e')
            ->where('v.user = :user')->setParameter('user', $this->session->requireUser())
            ->orderBy('e.startsAt', 'DESC')->addOrderBy('v.createdAt', 'DESC')->addOrderBy('v.id', 'DESC');

        return $this->pages->of($qb, 'COUNT(v.id)', Volunteer::class, $this->view->mine(...), $operation, $context);
    }

    /**
     * BEN-06 : créneaux à venir ouverts au libre-service, postes internes compris — donc réservés à
     * une candidature **acceptée** sur un évènement publié (Q-b16). Ni besoins ni effectif, seulement
     * « complet ».
     *
     * @return list<SelfServiceShift>
     */
    private function selfService(Volunteer $volunteer): array
    {
        $event = $volunteer->event;
        if (VolunteerStatus::Accepted !== $volunteer->status || !EventLifecycle::isPublic($event->status)) {
            throw Api::notFound();
        }
        /** @var list<VolunteerShift> $shifts */
        $shifts = $this->em->createQuery(\sprintf('SELECT s, p, l FROM %s s JOIN s.post p LEFT JOIN p.location l WHERE s.event = :event AND s.selfService = true AND s.endsAt > :now ORDER BY s.startsAt ASC, s.id ASC', VolunteerShift::class))
            ->setParameter('event', $event)->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)->getResult();
        $filled = $this->reader->filled($shifts);
        $assigned = [];
        foreach ($this->reader->assignments([$volunteer])[$volunteer->id->toRfc4122()] ?? [] as $assignment) {
            if (AssignmentTransitions::isActive($assignment->status)) {
                $assigned[$assignment->shift->id->toRfc4122()] = true;
            }
        }

        return array_map(fn (VolunteerShift $shift): SelfServiceShift => new SelfServiceShift(
            id: $shift->id,
            postId: $shift->post->id,
            postName: $shift->post->name,
            startsAt: VolunteerView::local($shift->startsAt, $event),
            endsAt: VolunteerView::local($shift->endsAt, $event),
            full: !Coverage::hasRoom($shift->maxVolunteers, $filled[$shift->id->toRfc4122()] ?? 0),
            assigned: isset($assigned[$shift->id->toRfc4122()]),
            locationFullName: $this->view->place($shift->post),
        ), $shifts);
    }

    /**
     * BENO-R4 : postes « proposés au public » seulement ; nom, description publique, horaires des
     * créneaux à venir. Jamais besoins, effectif, consignes, équipe ni emplacement (I-b04). Le titre
     * d'une séance liée n'apparaît que si elle est elle-même publique (SEC-25).
     *
     * @return list<PublicVolunteerPost>
     */
    private function publicPosts(Event $event): array
    {
        if (!$this->applicationsOpen($event)) {
            throw Api::notFound();
        }
        $posts = $this->reader->posts($event, null, true);
        $now = $this->clock->now();
        $schedulePublic = EventLifecycle::isSchedulePublic($event->status, $event->schedulePublished);
        $byPost = [];
        foreach ($this->reader->shiftsOf($posts) as $shift) {
            if ($shift->endsAt <= $now) {
                continue;
            }
            $session = $shift->session;
            $byPost[$shift->post->id->toRfc4122()][] = new PublicShift(
                $shift->id,
                VolunteerView::local($shift->startsAt, $event),
                VolunteerView::local($shift->endsAt, $event),
                null !== $session && $schedulePublic && $session->visible && SessionStatus::Planned === $session->status ? $session->title : null,
            );
        }

        return array_map(static fn (VolunteerPost $post): PublicVolunteerPost => new PublicVolunteerPost(
            id: $post->id,
            name: $post->name,
            shifts: $byPost[$post->id->toRfc4122()] ?? [],
            publicDescription: $post->publicDescription,
        ), $posts);
    }

    // ---- Liens signés : contrôles préalables à la lecture de la charge ----

    /**
     * @param array<string, mixed> $context
     */
    private function confirmable(array $context): ?object
    {
        $token = Api::bodyField($context, 'token');
        if (!\is_string($token)) {
            return null;
        }
        [, $volunteer] = $this->links->resolve($token, SignedLinkPurpose::Confirm);
        if (!EventLifecycle::isPublic($volunteer->event->status)) {
            // SEC-25 : confirmer est une écriture publique.
            throw Api::notFound();
        }

        return $volunteer;
    }

    /**
     * Cible d'une autre candidature que celle du lien : 404 (SEC-07).
     *
     * @param array<string, mixed>                                  $context
     * @param class-string<ShiftWish>|class-string<ShiftAssignment> $class
     */
    private function linkTarget(array $context, string $class): ?object
    {
        $token = Api::bodyField($context, 'token');
        $targetId = Api::uuid(Api::bodyField($context, 'targetId'));
        if (!\is_string($token) || null === $targetId) {
            return null;
        }
        [, $volunteer] = $this->links->resolve($token);
        $target = $this->em->find($class, $targetId);
        if (null === $target || $target->volunteer !== $volunteer) {
            throw Api::notFound();
        }

        return $target;
    }

    /**
     * SEC-22, Q-b18 : seul le compte dont l'adresse est celle de la fiche peut la rattacher.
     *
     * @param array<string, mixed> $context
     */
    private function attachable(array $context): ?object
    {
        $token = Api::bodyField($context, 'token');
        if (!\is_string($token)) {
            return null;
        }
        [, $volunteer] = $this->links->resolve($token);
        self::assertAddressedTo($volunteer, $this->session->requireUser());

        return $volunteer;
    }

    public static function assertAddressedTo(Volunteer $volunteer, User $user): void
    {
        if (null === $volunteer->emailCanonical || $volunteer->emailCanonical !== $user->getEmail()) {
            throw ApiProblemException::forbidden('wrong_account', 'Ce lien a été envoyé à une autre adresse que celle de votre compte.');
        }
    }
}
