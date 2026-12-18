<?php

declare(strict_types=1);

namespace App\Security\Session;

use App\Account\Session\Transport;
use App\Security\Http\ProblemResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Authentification par jeton opaque (SEC-11), lu dans le cookie `__Host-conventionist` (site) ou
 * dans `Authorization: Bearer` (application). `ClientRequestGuard` a déjà refusé la présence des
 * deux. Le compte et ses rôles sont relus en base à chaque requête : un retrait de rôle, une
 * révocation ou une désactivation prennent effet immédiatement.
 */
final class SessionTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(private readonly SessionManager $sessions)
    {
    }

    public function supports(Request $request): bool
    {
        return $request->cookies->has(SessionCookie::NAME) || $request->headers->has('Authorization');
    }

    public function authenticate(Request $request): Passport
    {
        $token = $this->extractToken($request);
        $session = null === $token ? null : $this->sessions->findValid($token);
        // Une session vit sur le transport qui l'a ouverte : le jeton d'un cookie n'est pas un
        // jeton Bearer, et inversement (SEC-11).
        $transport = $request->cookies->has(SessionCookie::NAME) ? Transport::Web : Transport::App;
        if (null === $session || $session->getTransport() !== $transport) {
            throw new CustomUserMessageAuthenticationException('session_invalid');
        }

        $request->attributes->set(CurrentSession::ATTRIBUTE, $session);
        $user = $session->getUser();

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn () => $user));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $response = ProblemResponse::create(401, 'session_invalid', 'Session inconnue, expirée ou révoquée.');
        if ($request->cookies->has(SessionCookie::NAME)) {
            $response->headers->setCookie(SessionCookie::clear());
        }

        return $response;
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return ProblemResponse::create(401, 'authentication_required', 'Authentification requise.');
    }

    private function extractToken(Request $request): ?string
    {
        $cookie = $request->cookies->get(SessionCookie::NAME);
        if (\is_string($cookie)) {
            return $cookie;
        }

        $header = (string) $request->headers->get('Authorization');
        if (1 === preg_match('/^Bearer ([A-Za-z0-9_-]+)$/', $header, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
