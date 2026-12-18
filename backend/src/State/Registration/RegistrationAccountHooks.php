<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Account\Deletion\AccountDeletionHandler;
use App\Account\Export\AccountDataExporter;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Registration;
use App\Entity\RegistrationBlock;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Cycle de vie d'un compte (CPT-06) côté inscriptions :
 *
 *  - suppression : les inscriptions actives à des séances non commencées sont annulées (places
 *    rendues) ; toutes sont anonymisées — ni nom, ni accompagnants, ni motif — en gardant effectif
 *    et présence pour les compteurs ; les blocages du compte disparaissent ;
 *  - export : ses inscriptions, avec les noms qu'il a saisis.
 */
final readonly class RegistrationAccountHooks implements AccountDeletionHandler, AccountDataExporter
{
    public function __construct(private EntityManagerInterface $em, private RegistrationReader $registrations, private RegistrationBook $book, private ClockInterface $clock)
    {
    }

    public function onAccountDeletion(User $user): void
    {
        $now = $this->clock->now();
        foreach ($this->em->getRepository(Registration::class)->findBy(['user' => $user]) as $registration) {
            if ($this->registrations->isActive($registration) && $registration->session->startsAt > $now) {
                $this->book->markCancelled($registration, RegistrationStatus::Cancelled, null);
            }
            foreach ($this->companionRows($registration) as $companion) {
                $this->em->remove($companion);
            }
            $registration->name = User::DELETED_DISPLAY_NAME;
            $registration->emailCanonical = null;
            $registration->manualContact = null;
            $registration->cancellationReason = null;
            $registration->user = null;
            $registration->anonymizedAt = $now;
        }
        foreach ($this->em->getRepository(RegistrationBlock::class)->findBy(['user' => $user]) as $block) {
            $this->em->remove($block);
        }
    }

    public function section(): string
    {
        return 'registrations';
    }

    public function export(User $user): array
    {
        $registrations = $this->em->getRepository(Registration::class)->findBy(['user' => $user], ['createdAt' => 'ASC', 'id' => 'ASC']);
        $companions = $this->registrations->companions($registrations);

        return array_map(static function (Registration $registration) use ($companions): array {
            $session = $registration->session;
            $zone = new \DateTimeZone($session->event->timezone);

            return [
                'id' => $registration->id->toRfc4122(),
                'eventName' => $session->event->name,
                'sessionTitle' => $session->title,
                'startsAt' => $session->startsAt->setTimezone($zone)->format(\DATE_ATOM),
                'endsAt' => $session->endsAt->setTimezone($zone)->format(\DATE_ATOM),
                'name' => $registration->name,
                'partySize' => $registration->partySize,
                'companions' => $companions[$registration->id->toRfc4122()] ?? [],
                'status' => $registration->status->value,
                'attended' => null !== $registration->checkedInAt,
                'cancellationReason' => $registration->cancellationReason,
                'createdAt' => $registration->createdAt->format(\DATE_ATOM),
            ];
        }, $registrations);
    }

    /**
     * @return list<\App\Entity\RegistrationCompanion>
     */
    private function companionRows(Registration $registration): array
    {
        return $this->em->getRepository(\App\Entity\RegistrationCompanion::class)->findBy(['registration' => $registration]);
    }
}
