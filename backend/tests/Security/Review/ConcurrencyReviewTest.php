<?php

declare(strict_types=1);

namespace App\Tests\Security\Review;

use App\Account\Session\Transport;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\AuthSession;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\LocationType;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\TimeSlot;
use App\Entity\TotpCredential;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueManager;
use App\Security\Token\OpaqueToken;
use App\Security\Token\SecretKey;
use App\Tests\Concurrency\ConcurrencyTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\Services;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Revue de sécurité — requêtes HTTP réellement parallèles (SEC-14, SEC-26), voters compris.
 */
#[Group('concurrency')]
#[Group('review')]
final class ConcurrencyReviewTest extends ConcurrencyTestCase
{
    private const int ROUNDS = 5;
    private const string RECOVERY = 'ABCD-EFGH-JKLM';

    /** S-12 : un code à usage unique n'est accepté qu'une fois, même par des requêtes simultanées. */
    #[DataProvider('secondFactors')]
    public function testOneTimeCodeIsAcceptedOnceUnderConcurrency(bool $recovery): void
    {
        $accepted = [];
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $user = $this->user("totp$round@example.test");
            $key = Services::get(static::getContainer(), SecretKey::class);
            $credential = new TotpCredential($user, $key->encrypt('totp-secret', ApiTester::TOTP_SECRET), new \DateTimeImmutable());
            $credential->enable(new \DateTimeImmutable(), [$key->fingerprint('totp-recovery', str_replace('-', '', self::RECOVERY))]);
            $this->em()->persist($credential);
            $this->em()->flush();
            $code = $recovery ? self::RECOVERY : TOTP::createFromSecret(ApiTester::TOTP_SECRET)->now();
            $results = $this->race(array_fill(0, 6, [TotpTask::class, ['user' => $user->getId()->toRfc4122(), 'code' => $code]]));
            $accepted[] = \count(self::succeeded($results));
        }
        self::assertSame(array_fill(0, self::ROUNDS, 1), $accepted, 'Nombre de vérifications réussies avec un même code, par tour.');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function secondFactors(): iterable
    {
        yield 'code TOTP' => [false];
        yield 'code de secours' => [true];
    }

    /** Deux gestionnaires se retirent l'un l'autre au même instant : il en reste toujours un. */
    #[DataProvider('managed')]
    public function testLastManagerSurvivesCrossRemoval(string $object): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $a = $this->user("a$round@example.test");
            $b = $this->user("b$round@example.test");
            [$venue, $event] = $this->event("r$round");
            $now = new \DateTimeImmutable();
            $rows = [];
            foreach ([$a, $b] as $user) {
                $rows[] = $row = 'event' === $object ? new EventManager($event, $user, $now) : new VenueManager($venue, $user, $now);
                $this->em()->persist($row);
            }
            $this->em()->flush();
            $path = 'event' === $object ? '/api/event-managers/' : '/api/venue-managers/';
            $results = $this->race([
                $this->http('DELETE', $path.$rows[1]->id, $this->token($a)),
                $this->http('DELETE', $path.$rows[0]->id, $this->token($b)),
            ]);
            $left = $this->scalar('event' === $object ? 'SELECT COUNT(*) FROM event_manager WHERE event_id = :id' : 'SELECT COUNT(*) FROM venue_manager WHERE venue_id = :id', ['id' => (string) ('event' === $object ? $event : $venue)->id]);
            self::assertSame(1, $left, (string) json_encode($results));
            $this->assertNoServerError($results);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function managed(): iterable
    {
        yield 'évènement' => ['event'];
        yield 'lieu' => ['venue'];
    }

    /** Deux animateurs se retirent l'un l'autre : l'activité garde un animateur. */
    public function testLastHostSurvivesCrossRemoval(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            [$activity, $hosts, $rows] = $this->hostedActivity("h$round");
            $results = $this->race([
                $this->http('DELETE', '/api/activity-hosts/'.$rows[1]->id, $this->token($hosts[0])),
                $this->http('DELETE', '/api/activity-hosts/'.$rows[0]->id, $this->token($hosts[1])),
            ]);
            self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM activity_host WHERE activity_id = :id', ['id' => (string) $activity->id]), (string) json_encode($results));
            $this->assertNoServerError($results);
        }
    }

    /** Deux co-animateurs proposent la même activité au même instant : une seule proposition active. */
    public function testOneActiveProposalPerActivityAndEvent(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            [, $event] = $this->event("p$round");
            [$activity, $hosts] = $this->hostedActivity("p$round");
            $body = ['activityId' => (string) $activity->id];
            $results = $this->race([
                $this->http('POST', '/api/events/'.$event->id.'/proposals', $this->token($hosts[0]), $body),
                $this->http('POST', '/api/events/'.$event->id.'/proposals', $this->token($hosts[1]), $body),
            ]);
            self::assertCount(1, self::succeeded($results), (string) json_encode($results));
            self::assertSame(['proposal_exists'], self::refusals($results));
            self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM proposal WHERE event_id = :id', ['id' => (string) $event->id]));
        }
    }

    /** Le plafond de 5 propositions actives par compte tient face à des envois simultanés. */
    public function testProposalLimitHoldsUnderConcurrency(): void
    {
        [, $event] = $this->event('limite');
        $user = $this->user('limite@example.test');
        $token = $this->token($user);
        $tasks = [];
        for ($i = 1; $i <= 8; ++$i) {
            $tasks[] = $this->http('POST', '/api/events/'.$event->id.'/proposals', $token, ['newActivity' => ['name' => "Activité $i", 'type' => 'workshop']]);
        }
        $results = $this->race($tasks);
        self::assertCount(5, self::succeeded($results), (string) json_encode($results));
        self::assertSame(array_fill(0, 3, 'proposal_limit'), self::refusals($results));
    }

    /** Deux gestionnaires placent deux propositions sur le même créneau : une seule séance. */
    public function testTwoPlacementsOnOneSlot(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            [$event, $slot, $proposals, $tokens] = $this->placement("s$round", 2);
            $body = ['version' => 1, 'timeSlotId' => (string) $slot->id];
            $results = $this->race([
                $this->http('POST', '/api/proposals/'.$proposals[0]->id.'/place', $tokens[0], $body),
                $this->http('POST', '/api/proposals/'.$proposals[1]->id.'/place', $tokens[1], $body),
            ]);
            self::assertCount(1, self::succeeded($results), (string) json_encode($results));
            self::assertSame(['slot_filled'], self::refusals($results));
            self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM session WHERE event_id = :id', ['id' => (string) $event->id]));
        }
    }

    /** Placement contre retrait ou refus de la même proposition : jamais une séance d'une proposition retirée. */
    #[DataProvider('oppositions')]
    public function testPlacementAgainstWithdrawalStaysConsistent(string $opposite): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            [$event, $slot, $proposals, $tokens, $host] = $this->placement("w$round", 1);
            $other = 'withdraw' === $opposite
                ? $this->http('POST', '/api/me/proposals/'.$proposals[0]->id.'/withdraw', $host, ['version' => 1])
                : $this->http('POST', '/api/proposals/'.$proposals[0]->id.'/decline', $tokens[1], ['version' => 1]);
            $results = $this->race([
                $this->http('POST', '/api/proposals/'.$proposals[0]->id.'/place', $tokens[0], ['version' => 1, 'timeSlotId' => (string) $slot->id]),
                $other,
            ]);
            $sessions = $this->scalar('SELECT COUNT(*) FROM session WHERE event_id = :id', ['id' => (string) $event->id]);
            $placed = $this->scalar("SELECT COUNT(*) FROM proposal WHERE id = :id AND status = 'placed'", ['id' => (string) $proposals[0]->id]);
            self::assertSame($sessions, $placed, (string) json_encode($results));
            self::assertCount(1, self::succeeded($results), (string) json_encode($results));
            $this->assertNoServerError($results);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oppositions(): iterable
    {
        yield 'retrait par l\'animateur' => ['withdraw'];
        yield 'refus par un autre gestionnaire' => ['decline'];
    }

    /** Deux inscriptions simultanées avec la même adresse : un seul compte, et la même réponse. */
    public function testConcurrentRegistrationsCreateOneAccount(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $body = ['email' => "double$round@example.test", 'displayName' => 'Double', 'password' => ApiTester::PASSWORD];
            $results = $this->race(array_fill(0, 3, $this->http('POST', '/api/auth/register', null, $body)));
            self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM app_user WHERE email = :email', ['email' => $body['email']]));
            $this->assertNoServerError($results);
            self::assertCount(1, array_unique(array_column($results, 'status')), (string) json_encode($results));
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{class-string<HttpTask>, array<string, scalar|null>}
     */
    private function http(string $method, string $uri, ?string $token, array $body = []): array
    {
        return [HttpTask::class, ['method' => $method, 'uri' => $uri, 'token' => $token, 'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR)]];
    }

    /**
     * @param list<array<string, scalar|null>> $results
     */
    private function assertNoServerError(array $results): void
    {
        foreach ($results as $result) {
            self::assertLessThan(500, (int) $result['status'], (string) json_encode($results));
        }
    }

    private function user(string $email): User
    {
        $now = new \DateTimeImmutable();
        $user = new User($email, 'Compte '.$email, 'fr', $now);
        $user->setPassword(Services::get(static::getContainer(), PasswordHasherFactoryInterface::class, 'security.password_hasher_factory')->getPasswordHasher(User::class)->hash(ApiTester::PASSWORD));
        $user->markVerified($now);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function token(User $user): string
    {
        $token = OpaqueToken::generate();
        $user = $this->em()->find(User::class, $user->getId());
        self::assertNotNull($user);
        $this->em()->persist(new AuthSession($user, OpaqueToken::hash($token), Transport::App, 'Test', new \DateTimeImmutable()));
        $this->em()->flush();

        return $token;
    }

    /**
     * @return array{Venue, Event, Location}
     */
    private function event(string $slug): array
    {
        $now = new \DateTimeImmutable();
        $venue = new Venue('Halle '.$slug, '1 rue du Test', $now);
        $this->em()->persist($venue);
        $floor = new Location($venue, LocationType::Floor, 'Étage');
        $this->em()->persist($floor);
        $room = new Location($venue, LocationType::Room, 'Salle');
        $room->parent = $floor;
        $this->em()->persist($room);
        $event = new Event($venue, 'Festival '.$slug, $slug, new \DateTimeImmutable('2037-04-19T10:00:00+02:00'), new \DateTimeImmutable('2037-04-21T18:00:00+02:00'), 'Europe/Paris', $now);
        $event->status = EventStatus::Published;
        $event->proposalsOpen = true;
        $this->em()->persist($event);
        $this->em()->flush();

        return [$venue, $event, $room];
    }

    /**
     * @return array{Activity, list<User>, list<ActivityHost>}
     */
    private function hostedActivity(string $prefix): array
    {
        $now = new \DateTimeImmutable();
        $activity = new Activity('Activité '.$prefix, ActivityType::Workshop, $now);
        $this->em()->persist($activity);
        $hosts = $rows = [];
        foreach (['un', 'deux'] as $name) {
            $hosts[] = $host = $this->user("$prefix-$name@example.test");
            $rows[] = $row = new ActivityHost($activity, $host, $now);
            $this->em()->persist($row);
        }
        $this->em()->flush();

        return [$activity, $hosts, $rows];
    }

    /**
     * Évènement à deux gestionnaires, un créneau vide, des propositions retenues.
     *
     * @return array{Event, TimeSlot, list<Proposal>, list<string>, string}
     */
    private function placement(string $slug, int $proposals): array
    {
        [, $event, $room] = $this->event($slug);
        $now = new \DateTimeImmutable();
        $managers = [$this->user("$slug-ge1@example.test"), $this->user("$slug-ge2@example.test")];
        foreach ($managers as $manager) {
            $this->em()->persist(new EventManager($event, $manager, $now));
        }
        $slot = new TimeSlot($event, $room, $event->startsAt->modify('+2 hours'), $event->startsAt->modify('+3 hours'));
        $this->em()->persist($slot);
        $list = [];
        $author = null;
        for ($i = 0; $i < $proposals; ++$i) {
            [$activity, $hosts] = $this->hostedActivity("$slug-$i");
            $author ??= $hosts[0];
            $proposal = new Proposal($activity, $event, $now);
            $proposal->submittedBy = $hosts[0];
            $proposal->status = ProposalStatus::Shortlisted;
            $this->em()->persist($proposal);
            $list[] = $proposal;
        }
        $this->em()->flush();
        self::assertNotNull($author);

        return [$event, $slot, $list, [$this->token($managers[0]), $this->token($managers[1])], $this->token($author)];
    }
}
