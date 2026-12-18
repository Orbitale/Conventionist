<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\Account\Mail\MailTemplate;
use App\Account\Mail\TransactionalMailer;
use App\Entity\SessionHost;
use App\Entity\User;
use App\Security\Session\CurrentSession;
use Doctrine\ORM\EntityManagerInterface;

/**
 * NOTIF-04 côté animateurs : une séance déplacée (si « Prévenir » est coché) ou annulée est
 * annoncée à ses animateurs validés ayant un compte actif — sauf à l'auteur du changement. Les
 * inscrits et les bénévoles sont prévenus par leurs domaines (`SessionChangeListener`).
 */
final readonly class HostChangeNotifier implements SessionChangeListener
{
    public const string DOMAIN = 'emails_schedule';

    public function __construct(
        private EntityManagerInterface $em,
        private TransactionalMailer $mailer,
        private ScheduleReader $reader,
        private CurrentSession $current,
    ) {
    }

    public function onSessionChange(SessionChange $change): void
    {
        if (!$change->notify) {
            return;
        }
        $session = $change->session;
        $event = $session->event;
        $zone = new \DateTimeZone($event->timezone);
        $actor = $this->current->user();

        foreach ($this->em->getRepository(SessionHost::class)->findBy(['session' => $session]) as $host) {
            $user = $host->user;
            if (!$user instanceof User || !$user->isActive() || (null !== $actor && $user->getId()->equals($actor->getId()))) {
                continue;
            }
            $parameters = [
                'session' => $session->title,
                'event' => $event->name,
                'when' => $session->startsAt->setTimezone($zone)->format('Y-m-d H:i'),
                'location' => $this->reader->fullName($session->location),
                'reason' => $change->reason ?? '—',
            ];
            $this->mailer->toAccount($user, new MailTemplate($change->cancelled ? 'session_cancelled' : 'session_moved', $parameters, null, self::DOMAIN));
        }
    }
}
