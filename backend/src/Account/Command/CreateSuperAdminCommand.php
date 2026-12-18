<?php

declare(strict_types=1);

namespace App\Account\Command;

use App\Account\Email\EmailCanonicalizer;
use App\Account\Email\InvalidEmail;
use App\Account\Instance\InstanceSettingsStore;
use App\Account\UserDirectory;
use App\Entity\User;
use App\Security\Password\PasswordPolicy;
use App\Security\Validation\PlainNameValidator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * INST-01 : le premier super-administrateur est créé en ligne de commande sur le serveur (aucun
 * formulaire public d'installation). Le compte naît vérifié ; il devra activer son second facteur
 * à la première connexion avant d'utiliser les fonctions d'instance (SEC-26).
 *
 * Le mot de passe est demandé au clavier (masqué) ou lu dans la variable d'environnement
 * `SUPER_ADMIN_PASSWORD` : jamais en argument, pour ne pas rester dans l'historique du shell.
 */
#[AsCommand(name: 'app:create-super-admin', description: 'Crée un compte super-administrateur (premier démarrage, INST-01).')]
final readonly class CreateSuperAdminCommand
{
    public function __construct(
        private UserDirectory $users,
        private EntityManagerInterface $em,
        private PasswordHasherFactoryInterface $hashers,
        private PasswordPolicy $policy,
        private InstanceSettingsStore $settings,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Adresse e-mail du compte')]
        string $email,
        #[Argument(description: 'Nom affiché')]
        string $displayName = 'Administrateur',
        #[Option(description: 'Langue du compte')]
        ?string $locale = null,
    ): int {
        try {
            $email = EmailCanonicalizer::canonicalize($email);
        } catch (InvalidEmail $e) {
            $io->error('Adresse e-mail invalide : '.$e->getMessage());

            return Command::FAILURE;
        }
        if ([] !== PlainNameValidator::violations($displayName) || '' === trim($displayName)) {
            $io->error('Nom affiché invalide (120 caractères au plus, texte brut sans URL).');

            return Command::FAILURE;
        }
        if (null !== $this->users->findByEmail($email)) {
            $io->error('Un compte existe déjà à cette adresse. Un rôle ne se donne à un compte existant que depuis l\'interface, par un super-administrateur.');

            return Command::FAILURE;
        }

        $password = getenv('SUPER_ADMIN_PASSWORD');
        if (false === $password || '' === $password) {
            $password = $io->askHidden('Mot de passe (12 caractères au moins)');
        }
        if (!\is_string($password) || '' === $password) {
            $io->error('Mot de passe manquant : saisissez-le ou définissez SUPER_ADMIN_PASSWORD.');

            return Command::FAILURE;
        }
        $violation = $this->policy->violation($password, [$email, $displayName]);
        if (null !== $violation) {
            $io->error(\sprintf('Mot de passe refusé (%s) : 12 à 128 caractères, difficile à deviner, absent des fuites connues.', $violation));

            return Command::FAILURE;
        }

        $now = $this->clock->now();
        $user = new User($email, trim($displayName), $this->settings->normalizeLocale($locale), $now);
        $user->setPassword($this->hashers->getPasswordHasher(User::class)->hash($password));
        $user->markVerified($now);
        $user->grantRole(User::ROLE_SUPER_ADMIN);
        $this->em->persist($user);
        $this->em->flush();

        $io->success(\sprintf('Super-administrateur %s créé. Connectez-vous puis activez le second facteur (obligatoire pour les fonctions d\'instance).', $email));

        return Command::SUCCESS;
    }
}
