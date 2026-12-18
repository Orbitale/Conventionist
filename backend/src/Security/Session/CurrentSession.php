<?php

declare(strict_types=1);

namespace App\Security\Session;

use App\Entity\AuthSession;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Session et compte de la requête en cours.
 */
final readonly class CurrentSession
{
    public const string ATTRIBUTE = '_conventionist_session';

    public function __construct(private RequestStack $requests, private Security $security)
    {
    }

    public function session(): ?AuthSession
    {
        $session = $this->requests->getMainRequest()?->attributes->get(self::ATTRIBUTE);

        return $session instanceof AuthSession ? $session : null;
    }

    public function user(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }

    public function requireUser(): User
    {
        return $this->user() ?? throw new \LogicException('Opération appelée sans compte authentifié : vérifiez sa règle `security`.');
    }

    public function requireSession(): AuthSession
    {
        return $this->session() ?? throw new \LogicException('Opération appelée sans session : vérifiez sa règle `security`.');
    }
}
