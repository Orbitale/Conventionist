<?php

declare(strict_types=1);

namespace App\ApiResource\Account;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Account\Input\EmailInput;
use App\ApiResource\Account\Input\LinkTokenInput;
use App\ApiResource\Account\Input\LoginInput;
use App\ApiResource\Account\Input\NoInput;
use App\ApiResource\Account\Input\PasswordConfirmationInput;
use App\ApiResource\Account\Input\RegisterInput;
use App\ApiResource\Account\Input\ResetPasswordInput;
use App\ApiResource\Account\Input\SessionFingerprintInput;
use App\ApiResource\Account\Input\VerifyEmailInput;
use App\Security\Http\Strict;
use App\State\Account\AuthProcessor;

/**
 * Accès au compte (FS §4.1) : création, vérification, connexion, déconnexion, mot de passe oublié.
 *
 * Toutes les opérations publiques répondent de façon identique que le compte existe ou non
 * (SEC-04). La connexion par le site (`X-Conventionist-Client: web`) pose le cookie
 * `__Host-conventionist` et ne renvoie pas de jeton ; par l'application (`app`), le jeton est
 * renvoyé une seule fois dans `token` et aucun cookie n'est posé (SEC-11).
 *
 * Échecs de connexion : 401 `invalid_credentials` (message unique), 401 `totp_required` puis
 * `invalid_totp` (après un mot de passe correct), 403 `email_not_verified` / `account_disabled`
 * (après un mot de passe correct), 429 `rate_limited` avec `Retry-After`.
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'Login',
    operations: [
        new Post(
            uriTemplate: '/auth/register',
            status: 202,
            openapi: new Operation(operationId: 'register', summary: 'Créer un compte (CPT-01) ; réponse identique que l\'adresse ait un compte ou non'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: RegisterInput::class,
            output: false,
            name: 'auth_register',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/verify-email',
            status: 204,
            openapi: new Operation(operationId: 'verifyEmail', summary: 'Vérifier son adresse par le jeton du lien reçu et le mot de passe choisi à l\'inscription'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: VerifyEmailInput::class,
            output: false,
            name: 'auth_verify_email',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/resend-verification',
            status: 202,
            openapi: new Operation(operationId: 'resendVerification', summary: 'Renvoyer le lien de vérification ; réponse identique dans tous les cas'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: EmailInput::class,
            output: false,
            name: 'auth_resend_verification',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/login',
            status: 200,
            openapi: new Operation(operationId: 'login', summary: 'Se connecter (CPT-02)'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: LoginInput::class,
            name: 'auth_login',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/logout',
            status: 204,
            openapi: new Operation(operationId: 'logout', summary: 'Se déconnecter : révoque la session présentée'),
            security: "is_granted('ROLE_USER')",
            input: NoInput::class,
            output: false,
            name: 'auth_logout',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/reauthenticate',
            status: 204,
            openapi: new Operation(operationId: 'reauthenticate', summary: 'Ressaisir son mot de passe (et son code TOTP) : valable 10 minutes (SEC-24)'),
            security: "is_granted('ROLE_USER')",
            input: PasswordConfirmationInput::class,
            output: false,
            name: 'auth_reauthenticate',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/revoke-session',
            status: 204,
            openapi: new Operation(operationId: 'revokeSessionByFingerprint', summary: 'Révoquer une session par l\'empreinte SHA-256 de son jeton (déconnexion faite hors ligne, SEC-15) ; réponse identique que la session existe ou non'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: SessionFingerprintInput::class,
            output: false,
            name: 'auth_revoke_session',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/forgot-password',
            status: 202,
            openapi: new Operation(operationId: 'forgotPassword', summary: 'Demander un lien de réinitialisation (CPT-03) ; réponse identique dans tous les cas'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: EmailInput::class,
            output: false,
            name: 'auth_forgot_password',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/reset-password',
            status: 204,
            openapi: new Operation(operationId: 'resetPassword', summary: 'Définir un nouveau mot de passe par le jeton du lien ; révoque toutes les sessions'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: ResetPasswordInput::class,
            output: false,
            name: 'auth_reset_password',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/accept-account-invitation',
            status: 204,
            openapi: new Operation(operationId: 'acceptAccountInvitation', summary: 'Créer son compte depuis une invitation de compte (INST-04) en définissant son mot de passe'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: ResetPasswordInput::class,
            output: false,
            name: 'auth_accept_account_invitation',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/confirm-email-change',
            status: 204,
            openapi: new Operation(operationId: 'confirmEmailChange', summary: 'Confirmer la nouvelle adresse par le jeton du lien reçu (CPT-04)'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: LinkTokenInput::class,
            output: false,
            name: 'auth_confirm_email_change',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/auth/cancel-email-change',
            status: 204,
            openapi: new Operation(operationId: 'cancelEmailChange', summary: 'Annuler un changement d\'adresse par le lien reçu à l\'ancienne adresse (7 jours)'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: LinkTokenInput::class,
            output: false,
            name: 'auth_cancel_email_change',
            processor: AuthProcessor::class,
        ),
        new Post(
            uriTemplate: '/email-blocks',
            status: 204,
            openapi: new Operation(operationId: 'blockEmails', summary: 'Ne plus recevoir d\'e-mail de cette instance (lien de désinscription, SEC-29)'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: LinkTokenInput::class,
            output: false,
            name: 'email_block',
            processor: AuthProcessor::class,
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class Login
{
    public function __construct(
        /** Jeton de session, renvoyé à l'application seulement (`X-Conventionist-Client: app`) ; nul pour le site. */
        #[ApiProperty(required: true)]
        public ?string $token,
        /** Échéance absolue de la session (UTC). */
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $expiresAt,
        /** Identifiant du compte connecté ; son détail se lit par `GET /api/me`. */
        #[ApiProperty(required: true)]
        public string $userId,
    ) {
    }
}
