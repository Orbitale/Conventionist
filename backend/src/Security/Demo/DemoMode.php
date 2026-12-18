<?php

declare(strict_types=1);

namespace App\Security\Demo;

use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Http\DenialReason;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Mode démonstration (SEC-19, DEMO-04) : activé par la seule variable d'environnement `APP_DEMO`,
 * lue au démarrage ; aucun réglage ni point d'API ne le modifie.
 */
final readonly class DemoMode
{
    /** Seul domaine d'adresse accepté par les formulaires publics en démonstration. */
    public const string EMAIL_DOMAIN = 'demo.invalid';

    public function __construct(
        #[Autowire(env: 'bool:APP_DEMO')]
        private bool $enabled,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Vrai si ce compte est un compte de démonstration verrouillé (DEMO-03).
     */
    public function locks(User $user): bool
    {
        return $this->enabled && $user->isDemo();
    }

    /**
     * Refuse (403 `demo_locked`) une fonction désactivée en démonstration.
     */
    public function denyIfEnabled(): void
    {
        if ($this->enabled) {
            throw ApiProblemException::forbidden(DenialReason::DEMO_LOCKED, 'Fonction désactivée en démonstration.');
        }
    }

    /**
     * En démonstration, les formulaires publics n'acceptent que des adresses `@demo.invalid`.
     */
    public function acceptsAddress(string $canonicalEmail): bool
    {
        return !$this->enabled || str_ends_with($canonicalEmail, '@'.self::EMAIL_DOMAIN);
    }
}
