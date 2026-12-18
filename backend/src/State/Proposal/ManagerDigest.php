<?php

declare(strict_types=1);

namespace App\State\Proposal;

use App\Account\Mail\MailTemplate;
use App\Account\Mail\TransactionalMailer;
use App\Entity\DigestItem;
use App\Entity\Enum\DigestKind;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Security\RateLimit\RateLimitGuard;
use App\State\Event\EventAccess;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Symfony\Component\Uid\Uuid;

/**
 * Résumé groupé aux gestionnaires (NOTIF-06) : au plus un e-mail par heure et par évènement, qui
 * **compte** les faits à traiter sans citer personne.
 *
 * `add()` met un fait en file, dans la transaction de l'appelant : utilisable par tous les domaines
 * (propositions, demandes, candidatures). La tâche périodique envoie toutes les natures.
 */
#[AsPeriodicTask(frequency: '5 minutes', method: 'send', jitter: 30)]
final readonly class ManagerDigest
{
    public function __construct(
        private EntityManagerInterface $em,
        private EventAccess $access,
        private TransactionalMailer $mailer,
        private RateLimitGuard $rateLimit,
        private ClockInterface $clock,
    ) {
    }

    public function add(Event $event, DigestKind $kind, Uuid $subjectId): void
    {
        $this->em->persist(new DigestItem($event, $kind, $subjectId, $this->clock->now()));
    }

    /**
     * @return int nombre d'évènements résumés
     */
    public function send(): int
    {
        $now = $this->clock->now();
        /** @var list<Event> $events */
        $events = $this->em->createQuery(\sprintf('SELECT e FROM %s e WHERE EXISTS (SELECT 1 FROM %s d WHERE d.event = e AND d.sentAt IS NULL) ORDER BY e.id', Event::class, DigestItem::class))->getResult();
        $summarized = 0;
        foreach ($events as $event) {
            $items = $this->em->getRepository(DigestItem::class)->findBy(['event' => $event, 'sentAt' => null]);
            $archived = EventStatus::Archived === $event->status;
            if (!$archived && !$this->rateLimit->tryConsume('manager_digest_event', $event->id->toRfc4122())) {
                continue;
            }
            // Marqués avant l'envoi : une panne d'envoi ne répète pas le même résumé.
            foreach ($items as $item) {
                $item->sentAt = $now;
            }
            $this->em->flush();
            if ($archived) {
                continue;
            }
            $parameters = ['event' => $event->name];
            foreach (DigestKind::cases() as $kind) {
                $parameters[$kind->value] = (string) \count(array_filter($items, static fn (DigestItem $i): bool => $i->kind === $kind));
            }
            foreach ($this->access->managers($event) as $manager) {
                if ($manager->user->isActive()) {
                    $this->mailer->toAccount($manager->user, new MailTemplate('digest', $parameters, domain: HostMailer::DOMAIN));
                }
            }
            ++$summarized;
        }
        $this->em->createQuery(\sprintf('DELETE FROM %s d WHERE d.sentAt < :limit', DigestItem::class))
            ->setParameter('limit', $now->modify('-30 days'), Types::DATETIMETZ_IMMUTABLE)->execute();

        return $summarized;
    }
}
