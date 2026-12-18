<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\TotpCredential;
use App\Entity\User;
use App\Security\Demo\DemoMode;
use App\Security\Token\SecretKey;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Comptes des données d'exemple (DEMO-02) : un compte de démonstration par rôle, et — hors mode
 * démonstration seulement — un super-administrateur local avec TOTP (SEC-19 : l'instance de
 * démonstration n'a aucun super-administrateur public).
 *
 * Les fixtures des domaines dépendent de celle-ci (`getDependencies()`) et retrouvent les comptes
 * par référence : `$this->getReference(AccountFixtures::ref('GL'), User::class)`.
 */
final class AccountFixtures extends Fixture
{
    public function __construct(
        private readonly ReferenceDate $referenceDate,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly DemoMode $demoMode,
        private readonly SecretKey $secretKey,
    ) {
    }

    public static function ref(string $role): string
    {
        return 'account-'.$role;
    }

    public function load(ObjectManager $manager): void
    {
        $createdAt = $this->referenceDate->at('-90 days 10:00');
        $hash = $this->hashers->getPasswordHasher(User::class)->hash(DemoAccounts::PASSWORD);

        foreach (DemoAccounts::ACCOUNTS as $role => [$email, $name]) {
            $user = new User($email, $name, 'fr', $createdAt);
            $user->setPassword($hash);
            $user->markVerified($createdAt);
            $user->setDemo(true);
            if ('AD' === $role) {
                $user->grantRole('ROLE_ADMIN');
            }
            $manager->persist($user);
            $this->addReference(self::ref($role), $user);
        }

        if (!$this->demoMode->isEnabled()) {
            $admin = new User(DemoAccounts::LOCAL_SUPER_ADMIN, 'Super-administrateur local', 'fr', $createdAt);
            $admin->setPassword($hash);
            $admin->markVerified($createdAt);
            $admin->grantRole('ROLE_SUPER_ADMIN');
            $manager->persist($admin);

            $totp = new TotpCredential($admin, $this->secretKey->encrypt('totp-secret', DemoAccounts::LOCAL_SUPER_ADMIN_TOTP_SECRET), $createdAt);
            $totp->enable($createdAt, []);
            $manager->persist($totp);
            $this->addReference(self::ref('SA'), $admin);
        }

        $manager->flush();
    }
}
