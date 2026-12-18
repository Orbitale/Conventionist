<?php

declare(strict_types=1);

namespace App\Security\Password;

use App\Security\Audit\AuditLogger;
use ZxcvbnPhp\Zxcvbn;

/**
 * Politique de mot de passe (SEC-04) : 12 à 128 caractères, score local zxcvbn d'au moins 3 sur 4,
 * refus des mots de passe compromis. Si le service de contrôle ne répond pas, le mot de passe est
 * accepté sur son seul score local et l'échec est journalisé.
 */
final readonly class PasswordPolicy
{
    public const int MIN_LENGTH = 12;
    public const int MAX_LENGTH = 128;
    public const int MIN_SCORE = 3;

    public const string TOO_SHORT = 'password.too_short';
    public const string TOO_LONG = 'password.too_long';
    public const string TOO_WEAK = 'password.too_weak';
    public const string COMPROMISED = 'password.compromised';

    public function __construct(private CompromisedPasswordChecker $checker, private AuditLogger $audit)
    {
    }

    /**
     * @param list<string> $userInputs données du compte (nom, adresse) pénalisées par l'estimateur
     *
     * @return string|null code de la règle enfreinte, ou nul si le mot de passe est accepté
     */
    public function violation(#[\SensitiveParameter] string $password, array $userInputs = []): ?string
    {
        $length = mb_strlen($password);
        if ($length < self::MIN_LENGTH) {
            return self::TOO_SHORT;
        }
        if ($length > self::MAX_LENGTH) {
            return self::TOO_LONG;
        }

        $strength = (new Zxcvbn())->passwordStrength($password, $userInputs);
        if (($strength['score'] ?? 0) < self::MIN_SCORE) {
            return self::TOO_WEAK;
        }

        $compromised = $this->checker->isCompromised($password);
        if (null === $compromised) {
            $this->audit->logFailure('password.breach_check_failed');

            return null;
        }

        return $compromised ? self::COMPROMISED : null;
    }
}
