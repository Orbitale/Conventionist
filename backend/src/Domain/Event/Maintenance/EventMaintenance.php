<?php

declare(strict_types=1);

namespace App\Domain\Event\Maintenance;

use App\Account\Mail\MailTemplate;
use App\Account\Mail\TransactionalMailer;
use App\Domain\Event\Audit\EventAudit;
use App\Domain\Event\EventAnonymizer;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Registration;
use App\Entity\Volunteer;
use App\Security\Doctrine\Transaction;
use App\State\Schedule\HostChangeNotifier;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * EVT-13 : à défaut d'action d'un gestionnaire, les inscriptions et candidatures d'un évènement
 * sont anonymisées **24 mois après sa fin**, ce qui est annoncé à ses gestionnaires **30 jours
 * avant**. L'annonce précède toujours : si la tâche n'a pas tourné à temps, l'anonymisation attend
 * 30 jours après l'annonce. Un évènement sans donnée à anonymiser est ignoré.
 *
 * Lancée chaque jour par le planificateur, ou par `bin/console app:event:maintenance`.
 */
#[AsPeriodicTask(frequency: '1 day', jitter: 600)]
final readonly class EventMaintenance
{
    public const int MONTHS = 24;
    public const int NOTICE_DAYS = 30;

    public function __construct(
        private EntityManagerInterface $em,
        private EventAnonymizer $anonymizer,
        private EventAudit $audit,
        private TransactionalMailer $mailer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{notices: int, anonymized: int}
     */
    public function __invoke(): array
    {
        $now = $this->clock->now();
        $due = $now->modify(\sprintf('-%d months', self::MONTHS));

        $notices = 0;
        foreach ($this->candidates('e.anonymizationNoticeSentAt IS NULL', $due->modify(\sprintf('+%d days', self::NOTICE_DAYS))) as $event) {
            $event->anonymizationNoticeSentAt = $now;
            $this->em->flush();
            $this->announce($event, max($event->endsAt->modify(\sprintf('+%d months', self::MONTHS)), $now->modify(\sprintf('+%d days', self::NOTICE_DAYS))));
            ++$notices;
        }

        $anonymized = 0;
        foreach ($this->candidates('e.anonymizationNoticeSentAt <= :noticed', $due, ['noticed' => $now->modify(\sprintf('-%d days', self::NOTICE_DAYS))]) as $event) {
            Transaction::run($this->em, function () use ($event, $now): void {
                $counts = $this->anonymizer->anonymize($event, $now);
                $this->audit->log('event.event.anonymized', $event, data: ['automatic' => true] + $counts);
            });
            ++$anonymized;
        }

        return ['notices' => $notices, 'anonymized' => $anonymized];
    }

    /**
     * Évènements finis avant `$endedBefore`, pas encore anonymisés, ayant des données à anonymiser.
     *
     * @param array<string, \DateTimeImmutable> $parameters
     *
     * @return list<Event>
     */
    private function candidates(string $condition, \DateTimeImmutable $endedBefore, array $parameters = []): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('e')->from(Event::class, 'e')
            ->where('e.anonymizedAt IS NULL AND e.endsAt <= :ended')->andWhere($condition)
            ->andWhere(\sprintf('EXISTS (SELECT 1 FROM %s r JOIN r.session s WHERE s.event = e) OR EXISTS (SELECT 1 FROM %s v WHERE v.event = e)', Registration::class, Volunteer::class))
            ->setParameter('ended', $endedBefore, Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('e.endsAt', 'ASC');
        foreach ($parameters as $name => $value) {
            $qb->setParameter($name, $value, Types::DATETIMETZ_IMMUTABLE);
        }
        /** @var list<Event> $events */
        $events = $qb->getQuery()->getResult();

        return $events;
    }

    private function announce(Event $event, \DateTimeImmutable $on): void
    {
        $template = new MailTemplate('anonymization_notice', [
            'object' => TransactionalMailer::objectName($event->name),
            'date' => $on->setTimezone(new \DateTimeZone($event->timezone))->format('Y-m-d'),
        ], null, HostChangeNotifier::DOMAIN);
        foreach ($this->em->getRepository(EventManager::class)->findBy(['event' => $event]) as $manager) {
            if ($manager->user->isActive()) {
                $this->mailer->toAccount($manager->user, $template);
            }
        }
    }
}
