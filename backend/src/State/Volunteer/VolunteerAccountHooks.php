<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Account\Admin\AccountRelation;
use App\Account\Admin\AccountRelationsProvider;
use App\Account\Deletion\AccountDeletionBlockerProvider;
use App\Account\Deletion\AccountDeletionHandler;
use App\Account\Deletion\DeletionBlocker;
use App\Account\Event\AccountEmailVerified;
use App\Account\Export\AccountDataExporter;
use App\Domain\Event\EventLifecycle;
use App\Domain\Volunteer\ApplicationTransitions;
use App\Entity\Enum\EventStatus;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\TeamLead;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Security\SignedLink\SignedLinks;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Ce que devient le bénévolat d'un compte (CPT-06, CPT-08) :
 *  - adresse vérifiée : les candidatures confirmées par lien à cette adresse lui sont rattachées ;
 *  - suppression : refusée au seul responsable d'une équipe d'un évènement en préparation ; sinon
 *    candidatures en cours retirées, puis toutes les fiches anonymisées ;
 *  - export de ses données, sans les notes internes.
 */
final readonly class VolunteerAccountHooks implements AccountDeletionBlockerProvider, AccountDeletionHandler, AccountDataExporter, AccountRelationsProvider
{
    public function __construct(
        private EntityManagerInterface $em,
        private VolunteerApplications $applications,
        private VolunteerReader $reader,
        private SignedLinks $links,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener]
    public function onEmailVerified(AccountEmailVerified $event): void
    {
        if ($this->applications->attachConfirmed($event->user) > 0) {
            $this->em->flush();
        }
    }

    /**
     * Un évènement terminé ou archivé ne bloque pas : l'équipe n'a plus rien à organiser, et plus
     * personne ne pourrait y nommer un remplaçant.
     */
    public function blockersFor(User $user): iterable
    {
        /** @var list<TeamLead> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT l, t FROM %s l JOIN l.team t JOIN t.event e WHERE l.user = :user AND e.status <> :archived AND e.endsAt > :now AND NOT EXISTS (SELECT 1 FROM %s o WHERE o.team = l.team AND o.user <> :user) ORDER BY e.startsAt ASC, t.position ASC', TeamLead::class, TeamLead::class))
            ->setParameter('user', $user)->setParameter('archived', EventStatus::Archived)->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)->getResult();
        foreach ($rows as $row) {
            yield new DeletionBlocker('sole_team_lead', 'VolunteerTeam', $row->team->id->toRfc4122(), $row->team->name);
        }
    }

    public function onAccountDeletion(User $user): void
    {
        $this->em->createQuery(\sprintf('DELETE FROM %s l WHERE l.user = :user', TeamLead::class))->setParameter('user', $user)->execute();

        $now = $this->clock->now();
        foreach ($this->em->getRepository(Volunteer::class)->findBy(['user' => $user]) as $volunteer) {
            if (ApplicationTransitions::isActive($volunteer->status) && !EventLifecycle::isFinished($volunteer->event->endsAt, $now)) {
                $this->applications->withdraw($volunteer);
            }
            $this->links->revoke($volunteer, null, false);
            // Mêmes champs que l'anonymisation d'un évènement (EVT-13) ; les compteurs restent justes.
            $volunteer->user = null;
            $volunteer->name = User::DELETED_DISPLAY_NAME;
            $volunteer->emailCanonical = null;
            $volunteer->phone = null;
            $volunteer->skills = null;
            $volunteer->message = null;
            $volunteer->availabilityComment = null;
            $volunteer->internalNotes = null;
            $volunteer->decisionMessage = null;
            $volunteer->anonymizedAt = $now;
            $this->em->createQuery(\sprintf('DELETE FROM %s a WHERE a.volunteer = :volunteer', VolunteerAvailability::class))->setParameter('volunteer', $volunteer)->execute();
            $this->em->createQuery(\sprintf('UPDATE %s w SET w.comment = NULL WHERE w.volunteer = :volunteer', ShiftWish::class))->setParameter('volunteer', $volunteer)->execute();
        }
    }

    /** ADM : rôles portés par le compte, vus du super-administrateur. */
    public function relationsOf(User $user): iterable
    {
        foreach ($this->em->getRepository(TeamLead::class)->findBy(['user' => $user], ['addedAt' => 'ASC']) as $lead) {
            yield new AccountRelation('team_lead', 'volunteer_team', $lead->team->id->toRfc4122(), $lead->team->name);
        }
    }

    public function section(): string
    {
        return 'volunteering';
    }

    public function export(User $user): array
    {
        $volunteers = $this->em->getRepository(Volunteer::class)->findBy(['user' => $user], ['createdAt' => 'ASC']);
        $availabilities = $this->reader->availabilities($volunteers);
        $wishes = $this->reader->wishes($volunteers);
        $assignments = $this->reader->assignments($volunteers);

        $applications = [];
        foreach ($volunteers as $volunteer) {
            $id = $volunteer->id->toRfc4122();
            $event = $volunteer->event;
            $local = static fn (?\DateTimeImmutable $instant): ?string => null === $instant ? null : VolunteerView::local($instant, $event)->format(\DATE_ATOM);
            $applications[] = [
                'volunteerId' => $id,
                'eventName' => $event->name,
                'status' => $volunteer->status->value,
                'appliedAt' => $local($volunteer->createdAt),
                'name' => $volunteer->name,
                'email' => VolunteerView::email($volunteer),
                'phone' => $volunteer->phone,
                'skills' => $volunteer->skills,
                'message' => $volunteer->message,
                'availabilityComment' => $volunteer->availabilityComment,
                'anywhere' => $volunteer->anywhere,
                'availabilities' => array_map(static fn (VolunteerAvailability $a): array => ['startsAt' => $local($a->startsAt), 'endsAt' => $local($a->endsAt)], $availabilities[$id] ?? []),
                'wishes' => array_map(static fn (ShiftWish $w): array => ['post' => $w->post->name, 'startsAt' => $local($w->startsAt), 'endsAt' => $local($w->endsAt), 'status' => $w->status->value, 'comment' => $w->comment], $wishes[$id] ?? []),
                'assignments' => array_map(static fn (ShiftAssignment $a): array => ['post' => $a->shift->post->name, 'startsAt' => $local($a->shift->startsAt), 'endsAt' => $local($a->shift->endsAt), 'status' => $a->status->value, 'arrivedAt' => $local($a->arrivedAt), 'leftAt' => $local($a->leftAt)], $assignments[$id] ?? []),
            ];
        }

        return [
            'applications' => $applications,
            'ledTeams' => array_map(static fn (TeamLead $lead): array => ['eventName' => $lead->team->event->name, 'teamName' => $lead->team->name, 'since' => $lead->addedAt->format(\DATE_ATOM)], $this->em->getRepository(TeamLead::class)->findBy(['user' => $user], ['addedAt' => 'ASC'])),
        ];
    }
}
