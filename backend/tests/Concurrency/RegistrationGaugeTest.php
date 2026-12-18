<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SignedLink;
use App\Security\Token\OpaqueToken;
use App\Tests\Concurrency\Task\RegistrationTask;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Uid\Uuid;

/**
 * INS-05, SEC-14 : la jauge n'est jamais dépassée, quoi qu'il arrive en même temps.
 */
#[Group('concurrency')]
#[Group('gauge')]
final class RegistrationGaugeTest extends RegistrationConcurrencyTestCase
{
    public function testThirtyPeopleForTenSeats(): void
    {
        $session = $this->session(10);
        $results = $this->race(array_map(static fn (string $user): array => self::registering($session, $user), $this->accounts(30)));

        self::assertCount(10, self::succeeded($results));
        self::assertSame(array_fill(0, 20, 'session_full'), self::refusals($results));
        self::assertSame(10, $this->seats($session));
    }

    public function testGroupsNeverSpillOver(): void
    {
        $session = $this->session(10);
        $results = $this->race(array_map(static fn (string $user): array => self::registering($session, $user, 3), $this->accounts(8)));

        self::assertCount(3, self::succeeded($results));
        self::assertSame(array_fill(0, 5, 'session_full'), self::refusals($results));
        self::assertSame(9, $this->seats($session));
    }

    public function testTheLastSeatHasOneWinnerEveryTime(): void
    {
        $users = $this->accounts(4);
        for ($round = 0; $round < 5; ++$round) {
            $session = $this->session(1);
            $results = $this->race(array_map(static fn (string $user): array => self::registering($session, $user), $users));
            self::assertCount(1, self::succeeded($results), 'Tour '.$round);
            self::assertSame(1, $this->seats($session));
        }
    }

    /**
     * Inscription, agrandissement d'un groupe et confirmation tardive se disputent les mêmes places.
     */
    public function testRegisterResizeAndLateConfirmationShareTheSameLock(): void
    {
        [$first, $second, $holder] = $this->accounts(3);
        $session = $this->session(4);
        self::assertCount(1, self::succeeded($this->race([self::registering($session, $holder)])));
        $registration = $this->connection()->fetchOne('SELECT id FROM registration');
        self::assertIsString($registration);
        $token = $this->expiredHold($session, 'tard@example.test', 2);

        $results = $this->race([
            self::registering($session, $first, 2),
            self::registering($session, $second, 2),
            [RegistrationTask::class, ['action' => 'resize', 'registration' => $registration, 'size' => 3]],
            [RegistrationTask::class, ['action' => 'confirm', 'token' => $token]],
        ]);

        // Trois places libres, chacun en veut deux de plus : un seul passe.
        self::assertCount(1, self::succeeded($results));
        self::assertSame(['session_full', 'session_full', 'session_full'], self::refusals($results));
        self::assertSame(3, $this->scalar("SELECT SUM(party_size) FROM registration WHERE status = 'confirmed'"));
    }

    /**
     * INS-11 : les demandes non confirmées ne retiennent jamais plus que leur part, même ensemble.
     */
    public function testPendingRequestsStayWithinTheirShare(): void
    {
        $session = $this->session(10);
        $tasks = [];
        for ($i = 0; $i < 8; ++$i) {
            $tasks[] = [RegistrationTask::class, ['action' => 'email', 'session' => $session, 'email' => 'demande'.$i.'@example.test']];
        }
        $results = $this->race($tasks);

        self::assertSame(['pending_limit'], array_values(array_unique(self::refusals($results))));
        self::assertGreaterThanOrEqual(1, $this->seats($session));
        self::assertLessThanOrEqual(2, $this->seats($session));
    }

    /**
     * Demande sans compte dont la retenue de places est échue, mais dont le lien vaut encore.
     */
    private function expiredHold(string $session, string $email, int $size): string
    {
        $em = $this->em();
        $entity = $em->find(Session::class, Uuid::fromString($session));
        self::assertNotNull($entity);
        $now = new \DateTimeImmutable();
        $registration = new Registration($entity, 'Retard', $size, RegistrationStatus::Pending, RegistrationOrigin::Public, 'fr', $now->modify('-1 hour'));
        $registration->emailCanonical = $email;
        $registration->confirmBefore = $now->modify('-45 minutes');
        $em->persist($registration);
        $token = OpaqueToken::generate();
        $link = new SignedLink(OpaqueToken::hash($token), SignedLinkPurpose::Confirm, $now->modify('+1 day'), $now);
        $link->registration = $registration;
        $em->persist($link);
        $em->flush();

        return $token;
    }
}
