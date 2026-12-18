<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Domain\Registration\PendingSeats;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\Session;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Token\SecretKey;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Demandes non confirmées par adresse cliente (INS-11 : 1 par séance, 3 par évènement).
 *
 * L'adresse cliente n'est pas une donnée de l'inscription : ce registre vit 15 minutes dans le
 * cache de l'application, sous une empreinte à clé, sans adresse IP ni e-mail en clair. Une demande
 * restée sans suite (adresse bloquée, déjà inscrite) y compte comme les autres : le refus suivant
 * ne révèle rien (INS-04). À utiliser sous le verrou `key()` de la transaction en cours.
 *
 * @phpstan-type Entry array{session: string, person: string, registration: string|null, until: int}
 */
final readonly class ClientLedger
{
    public function __construct(
        private CacheItemPoolInterface $cache,
        private SecretKey $secretKey,
        private RateLimitGuard $rateLimit,
        private EntityManagerInterface $em,
        private RegistrationReader $reader,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Clé du client pour cet évènement : à verrouiller avant toute lecture.
     */
    public function key(Event $event): string
    {
        return 'registration_client_'.$this->secretKey->fingerprint('registration-client', $event->id->toRfc4122().'|'.$this->rateLimit->clientKey());
    }

    /**
     * Demande en cours de ce même client pour cette même adresse et cette séance : la renvoyer la
     * remplace (INS-04), sans s'opposer à elle-même.
     */
    public function own(Session $session, string $email): ?Registration
    {
        foreach ($this->entries($session->event) as $entry) {
            if ($this->isSame($entry, $session, $email) && null !== $entry['registration']) {
                return $this->em->find(Registration::class, Uuid::fromString($entry['registration']));
            }
        }

        return null;
    }

    public function allows(Session $session, string $email): bool
    {
        $others = array_filter($this->entries($session->event), fn (array $entry): bool => !$this->isSame($entry, $session, $email));
        $onSession = array_filter($others, static fn (array $entry): bool => $entry['session'] === $session->id->toRfc4122());

        return PendingSeats::clientAllowed(\count($onSession), \count($others));
    }

    public function record(Session $session, string $email, ?Registration $registration): void
    {
        $entries = array_values(array_filter($this->entries($session->event), fn (array $entry): bool => !$this->isSame($entry, $session, $email)));
        $lifetime = new \DateInterval(PendingSeats::LIFETIME);
        $entries[] = [
            'session' => $session->id->toRfc4122(),
            'person' => $this->person($email),
            'registration' => $registration?->id->toRfc4122(),
            'until' => $this->clock->now()->add($lifetime)->getTimestamp(),
        ];
        $item = $this->cache->getItem($this->key($session->event));
        $item->set($entries);
        $item->expiresAfter($lifetime);
        $this->cache->save($item);
    }

    /**
     * Demandes encore retenues : ni échues, ni confirmées, annulées ou remplacées depuis.
     *
     * @return list<Entry>
     */
    private function entries(Event $event): array
    {
        /** @var list<Entry>|null $entries */
        $entries = $this->cache->getItem($this->key($event))->get();
        $now = $this->clock->now()->getTimestamp();

        return array_values(array_filter($entries ?? [], function (array $entry) use ($now): bool {
            if ($entry['until'] <= $now) {
                return false;
            }
            if (null === $entry['registration']) {
                return true;
            }
            $registration = $this->em->find(Registration::class, Uuid::fromString($entry['registration']));

            return null !== $registration && null !== $registration->confirmBefore && $this->reader->isActive($registration);
        }));
    }

    /**
     * @param Entry $entry
     */
    private function isSame(array $entry, Session $session, string $email): bool
    {
        return $entry['session'] === $session->id->toRfc4122() && hash_equals($entry['person'], $this->person($email));
    }

    private function person(string $email): string
    {
        return $this->secretKey->fingerprint('registration-client-person', $email);
    }
}
