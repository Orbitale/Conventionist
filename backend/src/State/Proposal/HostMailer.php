<?php

declare(strict_types=1);

namespace App\State\Proposal;

use App\Account\Mail\MailTemplate;
use App\Account\Mail\TransactionalMailer;
use App\Entity\Event;
use App\Entity\Session;
use App\Entity\User;
use App\State\Schedule\ScheduleReader;

/**
 * E-mails aux animateurs (NOTIF-03, NOTIF-09), dans leur langue. Un message par compte actif ;
 * les textes sont ramenés à une ligne de 80 caractères par le service d'envoi.
 */
final readonly class HostMailer
{
    public const string DOMAIN = 'emails_proposal';

    public function __construct(private TransactionalMailer $mailer, private ScheduleReader $reader)
    {
    }

    /**
     * @param list<User>            $recipients
     * @param array<string, string> $parameters
     */
    public function send(array $recipients, string $key, Event $event, array $parameters, ?string $message = null): void
    {
        $sent = [];
        foreach ($recipients as $user) {
            $id = $user->getId()->toRfc4122();
            if (isset($sent[$id]) || !$user->isActive()) {
                continue;
            }
            $sent[$id] = true;
            $this->mailer->toAccount($user, new MailTemplate($key, $parameters + ['event' => $event->name, 'message' => $message ?? '—'], domain: self::DOMAIN));
        }
    }

    /**
     * @return array<string, string>
     */
    public function sessionParameters(Session $session): array
    {
        return [
            'session' => $session->title,
            'when' => $session->startsAt->setTimezone(new \DateTimeZone($session->event->timezone))->format('Y-m-d H:i'),
            'location' => $this->reader->fullName($session->location),
        ];
    }
}
