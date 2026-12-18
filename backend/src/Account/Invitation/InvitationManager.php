<?php

declare(strict_types=1);

namespace App\Account\Invitation;

use App\Account\Email\EmailCanonicalizer;
use App\Account\Mail\MailOutcome;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\SiteLinks;
use App\Account\Mail\TransactionalMailer;
use App\Account\UserDirectory;
use App\Entity\Invitation;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Token\OpaqueToken;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Authorization\UserAuthorizationCheckerInterface;

/**
 * Mécanisme générique des invitations à un rôle contextuel (ROL-04, SEC-22).
 *
 * Inviter ne rattache rien et ne révèle rien : la réponse de l'appelant doit être la même que
 * l'adresse ait un compte ou non. Le droit n'existe qu'après acceptation par un compte connecté,
 * vérifié, dont l'adresse est celle de l'invitation.
 */
final readonly class InvitationManager
{
    public const string LIFETIME = 'P7D';

    /**
     * @param iterable<InvitationType<object>> $types
     */
    public function __construct(
        #[AutowireIterator('app.invitation_type')]
        private iterable $types,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private UserDirectory $users,
        private TransactionalMailer $mailer,
        private SiteLinks $links,
        private RateLimitGuard $rateLimit,
        private AuditLogger $audit,
        private UserAuthorizationCheckerInterface $authorization,
    ) {
    }

    /**
     * Crée (ou renouvelle) l'invitation de `$email` au rôle `$typeCode` sur `$target` et envoie
     * l'e-mail. Limite : 10 invitations par heure et par compte.
     *
     * L'appelant a déjà vérifié le droit d'inviter (voter) et la ré-authentification si le type
     * l'exige (gestionnaires : SEC-24).
     *
     * @return array{Invitation, MailOutcome}
     */
    public function invite(User $inviter, string $typeCode, object $target, string $email): array
    {
        $type = $this->type($typeCode);
        $this->rateLimit->consume('invitation_account', $this->rateLimit->accountKey($inviter));

        $email = EmailCanonicalizer::canonicalize($email);
        $now = $this->clock->now();
        $targetId = $type->targetId($target);

        // Une seule invitation en attente par (type, objet, adresse) : la précédente est révoquée.
        foreach ($this->em->getRepository(Invitation::class)->findBy(['type' => $typeCode, 'targetId' => $targetId, 'email' => $email, 'status' => InvitationStatus::Pending]) as $previous) {
            $previous->revoke($now);
        }

        $token = OpaqueToken::generate();
        $label = TransactionalMailer::objectName($type->targetLabel($target));
        $invitation = new Invitation($typeCode, $targetId, $label, $email, $inviter, OpaqueToken::hash($token), $now, $now->add(new \DateInterval(self::LIFETIME)));
        $this->em->persist($invitation);
        $this->em->flush();

        $this->audit->log('invitation.created', $invitation, ['type' => $typeCode], $type->auditScope($target), $inviter);

        // Aucun texte libre autre que le nom de l'objet ; même e-mail que l'adresse ait un compte ou non.
        $recipient = $this->users->findByEmail($email);
        $locale = $recipient?->getLocale() ?? $inviter->getLocale();
        $template = new MailTemplate('invitation', ['object' => $label], $this->links->page($locale, SiteLinks::INVITATION, $token));
        $outcome = null !== $recipient && $recipient->isActive()
            ? $this->mailer->toAccount($recipient, $template)
            : $this->mailer->toUnverifiedAddress($email, $locale, $template);

        return [$invitation, $outcome];
    }

    /**
     * Invitations en attente d'un objet : la liste ne montre que l'adresse saisie (ROL-04).
     *
     * @return list<Invitation>
     */
    public function pendingForTarget(string $typeCode, object $target): array
    {
        $invitations = $this->em->getRepository(Invitation::class)->findBy(
            ['type' => $typeCode, 'targetId' => $this->type($typeCode)->targetId($target), 'status' => InvitationStatus::Pending],
            ['createdAt' => 'ASC'],
        );
        $now = $this->clock->now();

        return array_values(array_filter($invitations, static fn (Invitation $i): bool => $i->isPending($now)));
    }

    /**
     * Invitations en attente adressées à ce compte vérifié (« Mon espace », CPT-07).
     *
     * @return list<Invitation>
     */
    public function pendingForUser(User $user): array
    {
        if (!$user->isActive()) {
            return [];
        }
        $invitations = $this->em->getRepository(Invitation::class)->findBy(['email' => $user->getEmail(), 'status' => InvitationStatus::Pending], ['createdAt' => 'ASC']);
        $now = $this->clock->now();

        return array_values(array_filter($invitations, static fn (Invitation $i): bool => $i->isPending($now)));
    }

    public function revoke(Invitation $invitation): void
    {
        $revoked = Transaction::run($this->em, function () use ($invitation): bool {
            $this->em->refresh($invitation, LockMode::PESSIMISTIC_WRITE);
            if (InvitationStatus::Pending !== $invitation->getStatus()) {
                return false; // Acceptée ou refusée entre-temps.
            }
            $invitation->revoke($this->clock->now());

            return true;
        });
        if (!$revoked) {
            return;
        }
        $this->audit->log('invitation.revoked', $invitation, ['type' => $invitation->getType()], $this->scopeOf($invitation));
    }

    /**
     * À appeler quand un compte vient de perdre un rôle sur un évènement, un lieu ou une activité,
     * dans la même transaction et sous le même verrou : ses invitations en attente qui reposaient
     * sur ce rôle tombent, quel que soit leur type (gestionnaire, organisateur, responsable
     * d'équipe, animateur). Un auteur qui garde le droit par ailleurs garde ses invitations.
     */
    public function revokeSentBy(User $inviter, object $authority): void
    {
        $this->em->flush();
        foreach ($this->em->getRepository(Invitation::class)->findBy(['inviter' => $inviter, 'status' => InvitationStatus::Pending]) as $invitation) {
            $type = $this->findType($invitation->getType());
            $target = $type?->findTarget($invitation->getTargetId());
            if (null === $type || null === $target || $type->authority($target) !== $authority || $this->inviterMayInvite($invitation, $type, $target)) {
                continue;
            }
            $invitation->revoke($this->clock->now());
            $this->audit->log('invitation.revoked', $invitation, ['type' => $invitation->getType(), 'reason' => 'inviter_lost_right'], $type->auditScope($target));
        }
        $this->em->flush();
    }

    /**
     * À la suppression d'un compte : les invitations qu'il a envoyées tombent avec ses rôles.
     */
    public function revokeAllSentBy(User $inviter): void
    {
        foreach ($this->em->getRepository(Invitation::class)->findBy(['inviter' => $inviter, 'status' => InvitationStatus::Pending]) as $invitation) {
            $invitation->revoke($this->clock->now());
        }
        $this->em->flush();
    }

    /**
     * À appeler quand l'objet cible disparaît.
     */
    public function revokeAllForTarget(string $typeCode, object $target): void
    {
        foreach ($this->pendingForTarget($typeCode, $target) as $invitation) {
            $invitation->revoke($this->clock->now());
        }
        $this->em->flush();
    }

    /**
     * Invitation en attente désignée par un jeton de lien, ou 400 `invalid_token` (essais limités).
     */
    public function findByToken(#[\SensitiveParameter] string $token): Invitation
    {
        $this->rateLimit->ensureAvailable('invalid_link_token_ip', $this->rateLimit->clientKey());

        $invitation = OpaqueToken::isWellFormed($token)
            ? $this->em->getRepository(Invitation::class)->findOneBy(['tokenHash' => OpaqueToken::hash($token)])
            : null;
        if (null === $invitation || !$invitation->isPending($this->clock->now()) || null === $this->targetOf($invitation)) {
            $this->rateLimit->tryConsume('invalid_link_token_ip', $this->rateLimit->clientKey());
            $this->audit->logFailure('token.invalid');

            throw ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
        }

        return $invitation;
    }

    /**
     * Vrai si le jeton désigne une invitation en attente adressée à `$canonicalEmail`. Sert à
     * créer un compte depuis le lien quand la création publique est fermée (ROL-04).
     */
    public function tokenMatchesAddress(#[\SensitiveParameter] string $token, string $canonicalEmail): bool
    {
        if (!OpaqueToken::isWellFormed($token)) {
            return false;
        }
        $invitation = $this->em->getRepository(Invitation::class)->findOneBy(['tokenHash' => OpaqueToken::hash($token)]);

        return null !== $invitation && $invitation->isPending($this->clock->now()) && hash_equals($invitation->getEmail(), $canonicalEmail);
    }

    /**
     * 403 `invitation_address_mismatch` si le compte n'est pas celui de l'adresse invitée (SEC-22).
     */
    public function ensureAddressedTo(Invitation $invitation, User $user): void
    {
        if (!$user->isActive() || !hash_equals($invitation->getEmail(), $user->getEmail())) {
            throw ApiProblemException::forbidden('invitation_address_mismatch', 'Cette invitation est adressée à un autre compte.');
        }
    }

    /**
     * Acceptation par un compte connecté et vérifié à l'adresse de l'invitation (SEC-22). Le droit
     * de l'auteur de l'invitation est relu sous le verrou de l'objet : s'il ne peut plus inviter,
     * l'invitation est révoquée (SEC-11).
     */
    public function accept(Invitation $invitation, User $user): void
    {
        $now = $this->clock->now();
        $this->ensureAddressedTo($invitation, $user);
        $target = $this->targetOf($invitation);
        if (null === $target || !$invitation->isPending($now)) {
            throw self::closed();
        }

        $type = $this->type($invitation->getType());
        $accepted = Transaction::run($this->em, function () use ($type, $target, $user, $invitation, $now): bool {
            $type->lockForAcceptance($target);
            $this->em->refresh($invitation, LockMode::PESSIMISTIC_WRITE);
            if (!$invitation->isPending($now)) {
                throw self::closed();
            }
            if (!$this->inviterMayInvite($invitation, $type, $target)) {
                $invitation->revoke($now);

                return false;
            }
            $type->grant($target, $user, $invitation);
            $invitation->accept($user, $now);

            return true;
        });
        if (!$accepted) {
            $this->audit->log('invitation.revoked', $invitation, ['type' => $invitation->getType(), 'reason' => 'inviter_lost_right'], $type->auditScope($target), $user);

            throw self::closed();
        }

        $this->audit->log('invitation.accepted', $invitation, ['type' => $invitation->getType()], $type->auditScope($target), $user);

        foreach ($type->notifiedOnAcceptance($target) as $manager) {
            if ($manager->isActive() && $manager !== $user) {
                $this->mailer->toAccount($manager, new MailTemplate('invitation_accepted', ['object' => $invitation->getTargetLabel(), 'name' => $user->getDisplayName()]));
            }
        }
    }

    public function decline(Invitation $invitation, User $user): void
    {
        if (!$user->isActive() || !hash_equals($invitation->getEmail(), $user->getEmail()) || !$invitation->isPending($this->clock->now())) {
            throw ApiProblemException::forbidden('invitation_address_mismatch', 'Cette invitation est adressée à un autre compte.');
        }
        $invitation->decline($this->clock->now());
        $this->em->flush();
        $this->audit->log('invitation.declined', $invitation, ['type' => $invitation->getType()], $this->scopeOf($invitation), $user);
    }

    /**
     * À la suppression d'un compte : ses invitations en attente sont retirées (CPT-06).
     */
    public function revokeAllForAddress(string $canonicalEmail): void
    {
        $now = $this->clock->now();
        foreach ($this->em->getRepository(Invitation::class)->findBy(['email' => $canonicalEmail, 'status' => InvitationStatus::Pending]) as $invitation) {
            $invitation->revoke($now);
        }
        $this->em->flush();
    }

    public function targetOf(Invitation $invitation): ?object
    {
        foreach ($this->types as $type) {
            if ($type->code() === $invitation->getType()) {
                return $type->findTarget($invitation->getTargetId());
            }
        }

        return null;
    }

    /**
     * @return InvitationType<object>|null
     */
    public function findType(string $code): ?InvitationType
    {
        foreach ($this->types as $type) {
            if ($type->code() === $code) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @return InvitationType<object>
     */
    private function type(string $code): InvitationType
    {
        $type = $this->findType($code);
        if (null !== $type) {
            return $type;
        }

        throw new \InvalidArgumentException(\sprintf('Type d\'invitation inconnu : « %s ». Implémentez %s dans le domaine concerné.', $code, InvitationType::class));
    }

    /**
     * @param InvitationType<object> $type
     */
    private function inviterMayInvite(Invitation $invitation, InvitationType $type, object $target): bool
    {
        $inviter = $invitation->getInviter();

        return null !== $inviter && $this->authorization->isGrantedForUser($inviter, $type->manageAttribute(), $target);
    }

    private static function closed(): ApiProblemException
    {
        return ApiProblemException::badRequest('invalid_token', 'Invitation expirée, révoquée ou déjà traitée.');
    }

    private function scopeOf(Invitation $invitation): ?object
    {
        $target = $this->targetOf($invitation);

        return null === $target ? null : $this->type($invitation->getType())->auditScope($target);
    }
}
