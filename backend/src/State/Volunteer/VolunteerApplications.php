<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\ApiResource\Common\TimeRangeInput;
use App\ApiResource\Volunteer\ShiftWishInput;
use App\Domain\Event\EventLifecycle;
use App\Domain\Volunteer\ApplicationTransitions;
use App\Domain\Volunteer\Period;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\DigestKind;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Enum\WishStatus;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\SignedLink\SignedLinks;
use App\State\Proposal\ManagerDigest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Ce que la **personne** fait de sa candidature, qu'elle passe par son compte ou par son lien de
 * gestion : mêmes règles, mêmes codes (BEN-05, BEN-07, BEN-08, Q-b08, Q-b15). Toutes les écritures
 * s'appellent dans une transaction, sous `StaffingLock`.
 */
final readonly class VolunteerApplications
{
    /** Souhaits actifs (à traiter ou acceptés) au plus par candidature (BEN-01). */
    public const int MAX_WISHES = 50;

    public function __construct(
        private EntityManagerInterface $em,
        private ShiftAssigner $assigner,
        private ManagerDigest $digest,
        private SignedLinks $links,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Une personne garde la lecture de sa candidature en tout état (SEC-25), mais n'y écrit que sur
     * un évènement publié (Q-b08) et tant qu'elle n'est ni refusée ni retirée (Q-b15).
     */
    public function assertEditable(Volunteer $volunteer): void
    {
        $this->assertEventAvailable($volunteer->event);
        if (!ApplicationTransitions::isEditable($volunteer->status)) {
            throw self::invalidState($volunteer);
        }
    }

    public function assertEventAvailable(Event $event): void
    {
        if (!EventLifecycle::isPublic($event->status)) {
            throw ApiProblemException::conflict('invalid_state', 'L\'évènement n\'est pas publié.', ['reason' => 'event_unavailable']);
        }
    }

    public static function invalidState(Volunteer $volunteer): ApiProblemException
    {
        return ApiProblemException::conflict('invalid_state', 'L\'état de la candidature ne permet pas cette action.', ['status' => $volunteer->status->value]);
    }

    /**
     * Coordonnées, compétences et disponibilités (BEN-05).
     *
     * @param list<TimeRangeInput> $availabilities
     */
    public function update(Volunteer $volunteer, string $name, ?string $phone, ?string $skills, array $availabilities, ?string $comment, bool $anywhere): void
    {
        $volunteer->name = trim($name);
        $volunteer->phone = self::text($phone);
        $volunteer->skills = self::text($skills);
        $volunteer->availabilityComment = self::text($comment);
        $volunteer->anywhere = $anywhere;
        $this->replaceAvailabilities($volunteer, $availabilities);
    }

    /**
     * @param list<TimeRangeInput> $availabilities
     */
    public function replaceAvailabilities(Volunteer $volunteer, array $availabilities): void
    {
        self::validateAvailabilities($availabilities);
        $this->em->createQuery(\sprintf('DELETE FROM %s a WHERE a.volunteer = :volunteer', VolunteerAvailability::class))->setParameter('volunteer', $volunteer)->execute();
        foreach ($availabilities as $range) {
            $this->em->persist(new VolunteerAvailability($volunteer, $range->startsAt, $range->endsAt));
        }
    }

    /**
     * @param list<TimeRangeInput> $availabilities
     */
    public static function validateAvailabilities(array $availabilities): void
    {
        $errors = [];
        foreach ($availabilities as $index => $range) {
            if ($range->endsAt <= $range->startsAt) {
                $errors[\sprintf('availabilities[%d].endsAt', $index)] = 'range.invalid';
            }
        }
        if ([] !== $errors) {
            Violations::fail($errors);
        }
    }

    /**
     * Souhait : un créneau existant, ou une plage proposée sur un poste (BEN-01, BEN-07). Un poste
     * interne, d'un autre évènement ou inconnu donne la même erreur : son existence n'est jamais
     * révélée (BENO-R4, SEC-07).
     */
    public function addWish(Volunteer $volunteer, ShiftWishInput $input, string $path = ''): ShiftWish
    {
        [$post, $shift, $startsAt, $endsAt] = $this->resolveWish($volunteer->event, $input, $path);

        $active = 0;
        foreach ($this->activeWishes($volunteer) as $wish) {
            ++$active;
            if (null !== $shift && $wish->shift === $shift) {
                Violations::fail([$path.'shiftId' => 'wish.duplicate']);
            }
        }
        if ($active >= self::MAX_WISHES) {
            throw ApiProblemException::conflict('wish_limit', 'Une candidature porte 50 souhaits actifs au plus.', ['limit' => self::MAX_WISHES]);
        }

        $wish = new ShiftWish($volunteer, $post, $startsAt, $endsAt, $this->clock->now());
        $wish->shift = $shift;
        $wish->comment = self::text($input->comment);
        $this->em->persist($wish);
        $this->em->flush();

        return $wish;
    }

    /**
     * @return array{VolunteerPost, VolunteerShift|null, \DateTimeImmutable, \DateTimeImmutable}
     */
    public function resolveWish(Event $event, ShiftWishInput $input, string $path = ''): array
    {
        $post = $this->em->find(VolunteerPost::class, $input->postId);
        if (null === $post || $post->event !== $event || !$post->public) {
            Violations::fail([$path.'postId' => 'post.unknown']);
        }
        $now = $this->clock->now();
        if (null !== $input->shiftId) {
            $shift = $this->em->find(VolunteerShift::class, $input->shiftId);
            if (null === $shift || $shift->post !== $post || $shift->endsAt <= $now) {
                Violations::fail([$path.'shiftId' => 'shift.unknown']);
            }

            return [$post, $shift, $shift->startsAt, $shift->endsAt];
        }
        if (null === $input->startsAt || null === $input->endsAt) {
            Violations::fail([$path.(null === $input->startsAt ? 'startsAt' : 'endsAt') => 'range.required']);
        }
        $code = Period::violation($input->startsAt, $input->endsAt) ?? ($input->endsAt <= $now ? 'range.past' : null);
        if (null !== $code) {
            Violations::fail([$path.'endsAt' => $code]);
        }

        return [$post, null, $input->startsAt, $input->endsAt];
    }

    /** Un souhait se retire tant qu'il n'est pas traité (BEN-05). */
    public function withdrawWish(ShiftWish $wish): void
    {
        if (WishStatus::Pending !== $wish->status) {
            throw ApiProblemException::conflict('invalid_state', 'Ce souhait a déjà été traité.', ['status' => $wish->status->value]);
        }
        $wish->status = WishStatus::Withdrawn;
        $wish->decidedAt = $this->clock->now();
    }

    /** BEN-08 : impossible une fois pointé. */
    public function resign(ShiftAssignment $assignment): void
    {
        $this->assigner->end($assignment, AssignmentStatus::Resigned);
        $this->digest->add($assignment->shift->event, DigestKind::VolunteerResignation, $assignment->id);
    }

    /**
     * Retrait de la candidature (BEN-08) : affectations non pointées désistées, souhaits retirés,
     * liens révoqués (SEC-17).
     *
     * @return list<ShiftAssignment> affectations désistées
     */
    public function withdraw(Volunteer $volunteer): array
    {
        if (!ApplicationTransitions::canWithdraw($volunteer->status)) {
            throw self::invalidState($volunteer);
        }
        $resigned = $this->assigner->notCheckedIn($volunteer);
        foreach ($resigned as $assignment) {
            $this->assigner->end($assignment, AssignmentStatus::Resigned);
        }
        foreach ($this->activeWishes($volunteer) as $wish) {
            if (WishStatus::Pending === $wish->status) {
                $this->withdrawWish($wish);
            }
        }
        $volunteer->status = VolunteerStatus::Withdrawn;
        $volunteer->confirmBefore = null;
        $this->links->revoke($volunteer, null, false);
        $this->digest->add($volunteer->event, DigestKind::VolunteerResignation, $volunteer->id);

        return $resigned;
    }

    /** Candidature en cours du compte à cet évènement, quelle que soit son origine. */
    public function activeFor(Event $event, User $user): ?Volunteer
    {
        return $this->em->getRepository(Volunteer::class)->findOneBy(['event' => $event, 'user' => $user, 'status' => ApplicationTransitions::ACTIVE]);
    }

    /**
     * Rattache une fiche à un compte (SEC-22) et révoque ses liens (SEC-17). L'appelant a vérifié
     * la preuve : lien suivi en étant connecté, ou candidature confirmée par lien à une adresse que
     * le compte a lui-même vérifiée. Refusé si le compte a déjà une candidature en cours.
     */
    public function attach(Volunteer $volunteer, User $user): void
    {
        if (ApplicationTransitions::isActive($volunteer->status)) {
            $active = $this->activeFor($volunteer->event, $user);
            if (null !== $active && $active !== $volunteer) {
                throw self::alreadyApplied($active);
            }
        }
        $volunteer->user = $user;
        $this->links->revoke($volunteer, null, false);
    }

    /**
     * CPT-08 : candidatures **confirmées par lien** à cette adresse, sans compte. Une fiche créée à
     * la main n'en fait jamais partie, même à la même adresse (SEC-22).
     */
    public function attachConfirmed(User $user): int
    {
        /** @var list<Volunteer> $volunteers */
        $volunteers = $this->em->createQuery(\sprintf('SELECT v FROM %s v WHERE v.emailCanonical = :email AND v.user IS NULL AND v.origin = :public AND v.status <> :unconfirmed ORDER BY v.id ASC', Volunteer::class))
            ->setParameters(['email' => $user->getEmail(), 'public' => VolunteerOrigin::Public, 'unconfirmed' => VolunteerStatus::PendingConfirmation])->getResult();
        $attached = 0;
        foreach ($volunteers as $volunteer) {
            try {
                $this->attach($volunteer, $user);
                ++$attached;
            } catch (ApiProblemException) {
                // Le compte a déjà sa propre candidature à cet évènement : celle-ci reste gérée par son lien.
            }
        }

        return $attached;
    }

    public static function alreadyApplied(Volunteer $volunteer): ApiProblemException
    {
        return ApiProblemException::conflict('already_applied', 'Vous avez déjà une candidature en cours à cet évènement.', ['volunteerId' => $volunteer->id->toRfc4122()]);
    }

    public static function text(?string $value): ?string
    {
        $value = null === $value ? '' : trim($value);

        return '' === $value ? null : $value;
    }

    /**
     * @return list<ShiftWish>
     */
    private function activeWishes(Volunteer $volunteer): array
    {
        return $this->em->getRepository(ShiftWish::class)->findBy(['volunteer' => $volunteer, 'status' => [WishStatus::Pending, WishStatus::Accepted]]);
    }
}
