<?php

declare(strict_types=1);

namespace App\Account\Token;

/**
 * Usages d'un jeton de compte et leur durée (SECURITY annexe A).
 */
enum AccountTokenPurpose: string
{
    case VerifyEmail = 'verify_email';
    case ResetPassword = 'reset_password';
    case AccountInvitation = 'account_invitation';
    case EmailChangeConfirm = 'email_change_confirm';
    case EmailChangeCancel = 'email_change_cancel';

    /**
     * Vrai si plusieurs jetons de cet usage restent valables ensemble pour un même compte : chaque
     * tentative d'inscription a le sien (une réinscription faite par un tiers n'invalide pas celui
     * du titulaire), et un lien d'annulation vaut ses 7 jours quoi qu'il arrive ensuite (SEC-24).
     */
    public function coexists(): bool
    {
        return self::VerifyEmail === $this || self::EmailChangeCancel === $this;
    }

    public function lifetime(): \DateInterval
    {
        return new \DateInterval(match ($this) {
            self::VerifyEmail, self::EmailChangeConfirm => 'PT24H',
            self::ResetPassword => 'PT1H',
            self::AccountInvitation => 'PT48H',
            self::EmailChangeCancel => 'P7D',
        });
    }
}
