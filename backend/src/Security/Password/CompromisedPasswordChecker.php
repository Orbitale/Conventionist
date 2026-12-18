<?php

declare(strict_types=1);

namespace App\Security\Password;

/**
 * Contrôle « mot de passe compromis » (SEC-04).
 */
interface CompromisedPasswordChecker
{
    /**
     * @return bool|null vrai si le mot de passe figure dans une fuite connue, faux sinon, nul si le
     *                   service n'a pas répondu (le mot de passe est alors accepté sur son score local)
     */
    public function isCompromised(#[\SensitiveParameter] string $password): ?bool;
}
