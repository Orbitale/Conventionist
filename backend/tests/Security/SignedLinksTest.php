<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Volunteer;
use App\Security\Http\ApiProblemException;
use App\Security\SignedLink\SignedLinks;
use App\Tests\Security\Tooling\RateLimits;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * SEC-17 : liens signés des actions sans compte.
 */
final class SignedLinksTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private SignedLinks $links;
    private Volunteer $volunteer;

    protected function setUp(): void
    {
        static::mockTime(new \DateTimeImmutable('2027-03-20 10:00:00'));
        self::bootKernel();
        $this->links = self::getContainer()->get(SignedLinks::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $now = new \DateTimeImmutable('2027-03-20 10:00:00');
        $venue = new Venue('Salle des fêtes', '1 rue de la Paix', $now);
        $event = new Event($venue, 'Festival', 'festival', $now->modify('+30 days'), $now->modify('+32 days'), 'Europe/Paris', $now);
        $this->volunteer = new Volunteer($event, 'Bastien', VolunteerStatus::PendingConfirmation, VolunteerOrigin::Public, 'fr', $now);
        $em->persist($venue);
        $em->persist($event);
        $em->persist($this->volunteer);
        $em->flush();
    }

    public function testConfirmationLinkIsSingleUseAndBoundToItsPurpose(): void
    {
        $token = $this->links->issue($this->volunteer, SignedLinkPurpose::Confirm, new \DateTimeImmutable('2027-03-27 10:00:00'));
        self::assertSame(43, \strlen($token));

        // Un lien de confirmation n'est pas un lien de gestion.
        $this->assertInvalid($token, SignedLinkPurpose::Manage);

        $link = $this->links->resolve($token, SignedLinkPurpose::Confirm);
        self::assertSame($this->volunteer, $link->volunteer);
        self::assertNotSame($token, $link->tokenHash);
        $this->links->consume($link);

        $this->assertInvalid($token, SignedLinkPurpose::Confirm);
    }

    public function testLinkExpires(): void
    {
        $token = $this->links->issue($this->volunteer, SignedLinkPurpose::Confirm, new \DateTimeImmutable('2027-03-20 10:15:00'));

        static::mockTime('+14 minutes +59 seconds');
        $this->links->resolve($token, SignedLinkPurpose::Confirm);
        static::mockTime('+1 second');
        $this->assertInvalid($token, SignedLinkPurpose::Confirm);
    }

    public function testManageLinkIsReusableUntilRevoked(): void
    {
        $token = $this->links->issue($this->volunteer, SignedLinkPurpose::Manage, new \DateTimeImmutable('2027-04-22 10:00:00'));
        $this->links->consume($this->links->resolve($token, SignedLinkPurpose::Manage));
        $this->links->resolve($token, SignedLinkPurpose::Manage);

        $this->links->revoke($this->volunteer);
        $this->assertInvalid($token, SignedLinkPurpose::Manage);
    }

    public function testIssuingANewLinkInvalidatesThePreviousOne(): void
    {
        $old = $this->links->issue($this->volunteer, SignedLinkPurpose::Manage, new \DateTimeImmutable('2027-04-22 10:00:00'));
        $new = $this->links->issue($this->volunteer, SignedLinkPurpose::Manage, new \DateTimeImmutable('2027-04-22 10:00:00'));

        $this->assertInvalid($old, SignedLinkPurpose::Manage);
        $this->links->resolve($new, SignedLinkPurpose::Manage);
    }

    public function testInvalidAttemptsAreLimitedThenRestored(): void
    {
        RateLimits::enable(self::getContainer(), 'invalid_link_token_ip');
        $token = $this->links->issue($this->volunteer, SignedLinkPurpose::Manage, new \DateTimeImmutable('2027-04-22 10:00:00'));

        for ($i = 0; $i < 10; ++$i) {
            $this->assertInvalid(str_repeat('B', 42).\chr(65 + $i), SignedLinkPurpose::Manage);
        }
        try {
            $this->links->resolve($token, SignedLinkPurpose::Manage);
            self::fail('La limite aurait dû être atteinte.');
        } catch (ApiProblemException $e) {
            self::assertSame(429, $e->getStatusCode());
        }

        static::mockTime('+1 hour +1 second');
        $this->links->resolve($token, SignedLinkPurpose::Manage);
    }

    private function assertInvalid(string $token, SignedLinkPurpose $purpose): void
    {
        try {
            $this->links->resolve($token, $purpose);
            self::fail('Le lien aurait dû être refusé.');
        } catch (ApiProblemException $e) {
            self::assertSame(400, $e->getStatusCode());
            self::assertSame('invalid_token', $e->problemCode);
        }
    }
}
