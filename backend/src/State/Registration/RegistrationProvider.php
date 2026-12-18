<?php

declare(strict_types=1);

namespace App\State\Registration;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\Domain\Registration\Audit\HostingAudit;
use App\Domain\Registration\RegistrationWindow;
use App\Domain\Schedule\CsvCell;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\RegistrationBlock;
use App\Entity\Session;
use App\Security\Http\Strict;
use App\Security\Http\Violations;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\CurrentSession;
use App\State\Activity\QueryPage;
use App\State\Event\Api;
use App\State\Event\WriteTarget;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lectures des inscriptions : les miennes (INS-06), celles de ma séance (PROP-10), celles d'un
 * évènement (INS-08, INS-12) et leur export ; cible des écritures. Le droit sur l'objet de l'URL
 * est vérifié par le voter.
 *
 * @implements ProviderInterface<object>
 */
final readonly class RegistrationProvider implements ProviderInterface
{
    public const int EXPORT_LIMIT = 20000;

    public function __construct(
        private EntityManagerInterface $em,
        private RegistrationReader $registrations,
        private RegistrationView $view,
        private RegistrantList $registrants,
        private CurrentSession $session,
        private QueryPage $pages,
        private Pagination $pagination,
        private RateLimitGuard $rateLimit,
        private HostingAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array
    {
        $target = $uriVariables['id'] ?? null;

        return match (Api::operationId($operation)) {
            'registerToSession' => $this->openSession($target),
            'listMyRegistrations' => $this->pages->of($this->mine($context), Registration::class, $this->view->mine(...), $operation, $context),
            'getMyRegistration' => $this->view->mine([$this->find(Registration::class, $target)])[0],
            'listSessionAttendees' => $this->pages->of($this->attendees($this->find(Session::class, $target), $context), Registration::class, $this->view->forHost(...), $operation, $context),
            'listEventRegistrations' => $this->pages->of($this->ofEvent($this->find(Event::class, $target), $context), Registration::class, $this->view->forManager(...), $operation, $context),
            'exportEventRegistrations' => $this->export($this->find(Event::class, $target), $context),
            'listEventRegistrants' => $this->registrants->page($this->find(Event::class, $target), $operation, $context),
            'listRegistrationBlocks' => Api::page($this->em->getRepository(RegistrationBlock::class)->findBy(['event' => $this->find(Event::class, $target)], ['createdAt' => 'DESC', 'id' => 'DESC']), fn (array $page): array => array_map($this->view->block(...), $page), $this->pagination, $operation, $context),
            'addAttendeeOnSite', 'addRegistrationManually' => new WriteTarget($this->find(Session::class, $target)->id->toRfc4122()),
            'createRegistrationBlock', 'cancelRegistrantRegistrations' => new WriteTarget($this->find(Event::class, $target)->id->toRfc4122()),
            'deleteRegistrationBlock' => new WriteTarget($this->find(RegistrationBlock::class, $target)->id->toRfc4122()),
            default => new WriteTarget($this->find(Registration::class, $target)->id->toRfc4122()),
        };
    }

    /**
     * INS-01, SEC-25 : une séance où l'on ne peut pas s'inscrire « n'existe pas » ici, avant même
     * de lire le corps. Revérifié sous verrou à l'écriture.
     */
    private function openSession(mixed $id): WriteTarget
    {
        $session = $this->find(Session::class, $id);
        if (!RegistrationWindow::isOpen($session, $this->clock->now())) {
            throw Api::notFound();
        }

        return new WriteTarget($session->id->toRfc4122());
    }

    /**
     * SEC-03 : les inscriptions du compte, quel que soit l'état de l'évènement (EVT-11).
     *
     * @param array<string, mixed> $context
     */
    private function mine(array $context): QueryBuilder
    {
        $qb = $this->query()->where('r.user = :user')->setParameter('user', $this->session->requireUser())
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('r.id', 'ASC');
        $eventId = $this->uuidParameter($context, 'eventId');
        if (null !== $eventId) {
            $qb->andWhere('e.id = :event')->setParameter('event', $eventId);
        }
        $period = Api::request($context)->query->getString('period');
        if (\in_array($period, ['upcoming', 'past'], true)) {
            $qb->andWhere('upcoming' === $period ? 's.endsAt > :now' : 's.endsAt <= :now')->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE);
        }

        return $qb;
    }

    /**
     * PROP-10 : par défaut, les inscriptions actives, à appeler ou à imprimer.
     *
     * @param array<string, mixed> $context
     */
    private function attendees(Session $session, array $context): QueryBuilder
    {
        $qb = $this->query()->where('r.session = :session')->setParameter('session', $session)
            ->orderBy('r.name', 'ASC')->addOrderBy('r.id', 'ASC');
        if (!$this->filterStatus($qb, $context)) {
            $this->registrations->onlyActive($qb);
        }

        return $qb;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function ofEvent(Event $event, array $context): QueryBuilder
    {
        $qb = $this->query()->where('s.event = :event')->setParameter('event', $event)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('s.id', 'ASC')->addOrderBy('r.name', 'ASC')->addOrderBy('r.id', 'ASC');
        if (!$this->filterStatus($qb, $context)) {
            $this->registrations->withoutExpired($qb);
        }
        $sessionId = $this->uuidParameter($context, 'sessionId');
        if (null !== $sessionId) {
            $qb->andWhere('s.id = :session')->setParameter('session', $sessionId);
        }
        $search = trim(Api::request($context)->query->getString('search'));
        if ('' !== $search) {
            $qb->andWhere('LOWER(r.name) LIKE :search OR u.email LIKE :search OR r.emailCanonical LIKE :search')->setParameter('search', RegistrantList::pattern($search));
        }

        return $qb;
    }

    /**
     * SEC-08, SEC-12 : export neutralisé contre l'injection de formule, journalisé, limité.
     *
     * @param array<string, mixed> $context
     */
    private function export(Event $event, array $context): Response
    {
        $user = $this->session->requireUser();
        $this->rateLimit->consume('export_account', $this->rateLimit->accountKey($user));

        /** @var list<Registration> $registrations */
        $registrations = $this->ofEvent($event, $context)->setMaxResults(self::EXPORT_LIMIT)->getQuery()->getResult();
        $zone = new \DateTimeZone($event->timezone);
        $csv = "\u{FEFF}".CsvCell::line(['day', 'start', 'session', 'name', 'party_size', 'companions', 'status', 'origin', 'attended', 'email', 'contact', 'registered_at', 'cancellation_reason']);
        foreach ($this->view->forManager($registrations) as $row) {
            $csv .= CsvCell::line([
                $row->sessionStartsAt->format('Y-m-d'),
                $row->sessionStartsAt->format('H:i'),
                $row->sessionTitle,
                $row->name,
                $row->partySize,
                implode(', ', $row->companions),
                $row->status->value,
                $row->origin->value,
                $row->attended ? 'yes' : 'no',
                $row->email,
                $row->manualContact,
                $row->createdAt->setTimezone($zone)->format('Y-m-d H:i'),
                $row->cancellationReason,
            ]);
        }
        $this->audit->log('event.registrations.exported', $event, ['registrations' => \count($registrations)], scope: $event, actor: $user);

        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => \sprintf('attachment; filename="inscriptions-%s.csv"', preg_replace('/[^a-z0-9-]+/', '-', $event->slug)),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ] + Strict::NO_OFFLINE_CACHE);
    }

    private function query(): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select('r', 's', 'e', 'l', 'u')->from(Registration::class, 'r')
            ->join('r.session', 's')->join('s.event', 'e')->join('s.location', 'l')->leftJoin('r.user', 'u');
    }

    /**
     * @param array<string, mixed> $context
     */
    private function filterStatus(QueryBuilder $qb, array $context): bool
    {
        $status = RegistrationStatus::tryFrom(Api::request($context)->query->getString('status'));
        if (null === $status) {
            return false;
        }
        $qb->andWhere('r.status = :status')->setParameter('status', $status);
        $this->registrations->withoutExpired($qb);

        return true;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function uuidParameter(array $context, string $name): ?string
    {
        $value = Api::request($context)->query->getString($name);
        if ('' === $value) {
            return null;
        }
        $uuid = Api::uuid($value);
        if (null === $uuid) {
            Violations::fail([$name => 'uuid.invalid']);
        }

        return $uuid->toRfc4122();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, mixed $id): object
    {
        return $this->em->find($class, Api::uuid($id) ?? throw Api::notFound()) ?? throw Api::notFound();
    }
}
