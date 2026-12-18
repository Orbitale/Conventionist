<?php

declare(strict_types=1);

namespace App\State\Event;

use App\Account\Deletion\AccountDeletionBlockerProvider;
use App\Account\Deletion\AccountDeletionHandler;
use App\Account\Deletion\DeletionBlocker;
use App\Account\Export\AccountDataExporter;
use App\Entity\Enum\SessionStatus;
use App\Entity\EventManager;
use App\Entity\SessionHost;
use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Ce que les évènements et le programme apportent au cycle de vie d'un compte (CPT-06) :
 *
 *  - suppression **refusée** si le compte est dernier gestionnaire d'un évènement, ou seul
 *    animateur (ayant un compte) d'une séance planifiée à venir ;
 *  - à la suppression : ses lignes de gestionnaire disparaissent ; ses lignes d'animateur restent
 *    pour l'historique, sans lien vers le compte, au nom de « Compte supprimé » ;
 *  - export de ses données : évènements gérés, séances animées.
 */
final readonly class EventAccountHooks implements AccountDeletionBlockerProvider, AccountDeletionHandler, AccountDataExporter
{
    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock)
    {
    }

    public function blockersFor(User $user): iterable
    {
        /** @var list<EventManager> $managed */
        $managed = $this->em->createQuery(\sprintf('SELECT m, e FROM %s m JOIN m.event e WHERE m.user = :user AND NOT EXISTS (SELECT 1 FROM %s o WHERE o.event = m.event AND o.user <> :user) ORDER BY e.startsAt ASC', EventManager::class, EventManager::class))
            ->setParameter('user', $user)->getResult();
        foreach ($managed as $row) {
            yield new DeletionBlocker('last_manager', 'Event', $row->event->id->toRfc4122(), $row->event->name);
        }

        /** @var list<SessionHost> $hosting */
        $hosting = $this->em->createQuery(\sprintf('SELECT h, s FROM %s h JOIN h.session s WHERE h.user = :user AND s.status = :planned AND s.startsAt > :now AND NOT EXISTS (SELECT 1 FROM %s o WHERE o.session = h.session AND o.user IS NOT NULL AND o.user <> :user) ORDER BY s.startsAt ASC', SessionHost::class, SessionHost::class))
            ->setParameters(['user' => $user, 'planned' => SessionStatus::Planned])->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)->getResult();
        foreach ($hosting as $row) {
            yield new DeletionBlocker('sole_host_of_upcoming_session', 'Session', $row->session->id->toRfc4122(), $row->session->title);
        }
    }

    public function onAccountDeletion(User $user): void
    {
        $this->em->createQuery(\sprintf('DELETE FROM %s m WHERE m.user = :user', EventManager::class))->setParameter('user', $user)->execute();
        $this->em->createQuery(\sprintf('UPDATE %s h SET h.user = NULL, h.displayName = :deleted WHERE h.user = :user', SessionHost::class))->setParameters(['user' => $user, 'deleted' => User::DELETED_DISPLAY_NAME])->execute();
    }

    public function section(): string
    {
        return 'events';
    }

    public function export(User $user): array
    {
        $managed = [];
        /** @var list<EventManager> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT m, e FROM %s m JOIN m.event e WHERE m.user = :user ORDER BY e.startsAt ASC', EventManager::class))->setParameter('user', $user)->getResult();
        foreach ($rows as $row) {
            $managed[] = ['eventId' => $row->event->id->toRfc4122(), 'eventName' => $row->event->name, 'managerSince' => $row->addedAt->format(\DATE_ATOM)];
        }

        $hosted = [];
        /** @var list<SessionHost> $hosts */
        $hosts = $this->em->createQuery(\sprintf('SELECT h, s, e FROM %s h JOIN h.session s JOIN s.event e WHERE h.user = :user ORDER BY s.startsAt ASC', SessionHost::class))->setParameter('user', $user)->getResult();
        foreach ($hosts as $host) {
            $session = $host->session;
            $zone = new \DateTimeZone($session->event->timezone);
            $hosted[] = [
                'sessionId' => $session->id->toRfc4122(),
                'eventName' => $session->event->name,
                'title' => $session->title,
                'displayName' => $host->displayName,
                'startsAt' => $session->startsAt->setTimezone($zone)->format(\DATE_ATOM),
                'endsAt' => $session->endsAt->setTimezone($zone)->format(\DATE_ATOM),
                'status' => $session->status->value,
            ];
        }

        return ['managedEvents' => $managed, 'hostedSessions' => $hosted];
    }
}
