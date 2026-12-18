<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Tests\Concurrency\Task\RegistrationTask;
use PHPUnit\Framework\Attributes\Group;

/**
 * INS-04, INS-06 : une personne, une inscription par séance, et un plafond de places simultanées,
 * même avec des requêtes parallèles.
 */
#[Group('concurrency')]
#[Group('registration-unique')]
final class RegistrationUniqueTest extends RegistrationConcurrencyTestCase
{
    public function testAnAccountRegistersOnceEvenWithParallelRequests(): void
    {
        $user = $this->account('double@example.test');
        for ($round = 0; $round < 3; ++$round) {
            $session = $this->session(20);
            $results = $this->race(array_fill(0, 6, self::registering($session, $user)));
            self::assertCount(1, self::succeeded($results), 'Tour '.$round);
            self::assertSame(array_fill(0, 5, 'already_registered'), self::refusals($results));
            self::assertSame(1, $this->seats($session));
        }
    }

    /**
     * L'adresse du compte et le même e-mail saisi sans compte désignent la même personne.
     */
    public function testAnEmailHasOneActiveRequestPerSession(): void
    {
        $user = $this->account('double@example.test');
        $session = $this->session(40);
        $email = [RegistrationTask::class, ['action' => 'email', 'session' => $session, 'email' => 'double@example.test']];
        $this->race([$email, self::registering($session, $user), $email, $email]);

        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM registration WHERE session_id = :id AND status = 'confirmed'", ['id' => $session]));
        self::assertLessThanOrEqual(1, $this->scalar("SELECT COUNT(*) FROM registration WHERE session_id = :id AND status = 'pending'", ['id' => $session]));
    }

    public function testTheSimultaneousSeatLimitHoldsAcrossSessions(): void
    {
        $user = $this->account('partout@example.test');
        $tasks = [];
        for ($i = 0; $i < 5; ++$i) {
            $tasks[] = self::registering($this->session(20, sameTime: true), $user, 2);
        }
        $results = $this->race($tasks);

        // Quatre places à la fois au plus : deux groupes de deux.
        self::assertCount(2, self::succeeded($results));
        self::assertSame(['person_limit', 'person_limit', 'person_limit'], self::refusals($results));
    }
}
