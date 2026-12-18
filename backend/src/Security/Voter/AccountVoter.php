<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Account\Totp\TotpManager;
use App\Entity\User;
use App\Security\Demo\DemoMode;
use App\Security\Http\DenialReason;
use App\Security\Session\CurrentSession;
use App\Security\Session\SessionPolicy;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Attributs transverses, utilisables dans toute règle `security` :
 *
 *  - `INSTANCE_ADMIN` : super-administrateur **avec second facteur actif** (SEC-26). Un SA sans
 *    TOTP est refusé avec le motif `totp_setup_required` ;
 *  - `RECENT_AUTH` : mot de passe (et TOTP) saisi depuis moins de 10 minutes sur cette session
 *    (SEC-24), sinon motif `reauthentication_required` ;
 *  - `NOT_DEMO_LOCKED` : refuse un compte de démonstration verrouillé (DEMO-03), motif `demo_locked` ;
 *  - `NOT_DEMO_INSTANCE` : refuse toute écriture d'instance en mode démonstration (DEMO-03).
 *
 * @extends Voter<string, mixed>
 */
final class AccountVoter extends Voter
{
    public const string INSTANCE_ADMIN = 'INSTANCE_ADMIN';
    public const string RECENT_AUTH = 'RECENT_AUTH';
    public const string NOT_DEMO_LOCKED = 'NOT_DEMO_LOCKED';
    public const string NOT_DEMO_INSTANCE = 'NOT_DEMO_INSTANCE';

    public function __construct(
        private readonly TotpManager $totp,
        private readonly CurrentSession $current,
        private readonly ClockInterface $clock,
        private readonly DemoMode $demo,
        private readonly DenialReason $denialReason,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::INSTANCE_ADMIN, self::RECENT_AUTH, self::NOT_DEMO_LOCKED, self::NOT_DEMO_INSTANCE], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || !$user->isActive()) {
            return false;
        }

        switch ($attribute) {
            case self::INSTANCE_ADMIN:
                if (!$user->isSuperAdmin()) {
                    return false;
                }
                if (!$this->totp->isEnabled($user)) {
                    $this->denialReason->set(DenialReason::TOTP_SETUP_REQUIRED);

                    return false;
                }

                return true;

            case self::RECENT_AUTH:
                $session = $this->current->session();
                if (null === $session || !SessionPolicy::isRecentlyAuthenticated($session, $this->clock->now())) {
                    $this->denialReason->set(DenialReason::REAUTHENTICATION_REQUIRED);

                    return false;
                }

                return true;

            case self::NOT_DEMO_LOCKED:
                if ($this->demo->locks($user)) {
                    $this->denialReason->set(DenialReason::DEMO_LOCKED);

                    return false;
                }

                return true;

            default:
                if ($this->demo->isEnabled()) {
                    $this->denialReason->set(DenialReason::DEMO_LOCKED);

                    return false;
                }

                return true;
        }
    }
}
