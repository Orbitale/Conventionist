<?php

declare(strict_types=1);

namespace App\Account\Invitation;

use App\Entity\Invitation;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Uuid;

/**
 * Un type d'invitation à un rôle contextuel (ROL-04), fourni par le domaine de l'objet cible :
 * gestionnaire de lieu, organisateur autorisé, gestionnaire d'évènement, responsable d'équipe,
 * co-animateur, animateur invité. Toute classe qui l'implémente est enregistrée automatiquement.
 *
 * Le mécanisme commun (`InvitationManager`) gère l'adresse, le jeton, l'expiration à 7 jours, la
 * révocation, l'e-mail, la limite de débit, le journal et l'acceptation par un compte connecté et
 * vérifié à cette adresse ; le type n'apporte que ce qui est propre à l'objet.
 *
 * @template TTarget of object
 */
#[AutoconfigureTag('app.invitation_type')]
interface InvitationType
{
    /**
     * Code stable, stocké dans l'invitation et exposé par l'API (`event_manager`, `venue_manager`…).
     */
    public function code(): string;

    /**
     * Attribut de voter exigé sur l'objet cible pour inviter, lister et révoquer (`EVENT_MANAGE`,
     * `VENUE_MANAGE`, `ACTIVITY_HOST`…). Sans ce droit, l'API générique répond 404.
     */
    public function manageAttribute(): string;

    /**
     * Vrai si inviter et révoquer exigent la ré-authentification (SEC-24 : gestionnaires).
     */
    public function requiresRecentAuth(): bool;

    /**
     * @return TTarget|null l'objet cible, ou nul s'il n'existe plus
     */
    public function findTarget(Uuid $id): ?object;

    /**
     * Identifiant de l'objet cible.
     *
     * @param TTarget $target
     */
    public function targetId(object $target): Uuid;

    /**
     * Nom de l'objet, seul texte libre de l'e-mail (tronqué à 80 caractères par le mécanisme).
     *
     * @param TTarget $target
     */
    public function targetLabel(object $target): string;

    /**
     * Objet qui porte le droit d'inviter : l'évènement, le lieu ou l'activité dont l'auteur de
     * l'invitation doit être gestionnaire ou animateur. Quand il perd ce rôle, ses invitations en
     * attente tombent (`InvitationManager::revokeSentBy()`).
     *
     * @param TTarget $target
     */
    public function authority(object $target): object;

    /**
     * Première étape de l'acceptation, en transaction : prend le verrou que prend aussi le retrait
     * d'un gestionnaire ou d'un animateur de l'objet, puis refuse (409) si son état ne permet pas
     * d'accepter — l'invitation reste alors en attente.
     *
     * @param TTarget $target
     */
    public function lockForAcceptance(object $target): void;

    /**
     * Donne réellement le droit au compte qui accepte. Doit être sans effet si le droit existe
     * déjà, et lever une `ApiProblemException` 409 si un plafond est atteint (20 gestionnaires…).
     * Toujours appelé après `lockForAcceptance()`, dans la même transaction.
     *
     * @param TTarget $target
     */
    public function grant(object $target, User $user, Invitation $invitation): void;

    /**
     * Comptes à prévenir de l'ajout effectif (tous les gestionnaires de l'objet, NOTIF-07).
     *
     * @param TTarget $target
     *
     * @return iterable<User>
     */
    public function notifiedOnAcceptance(object $target): iterable;

    /**
     * Évènement ou lieu auquel rattacher les entrées de journal (EVT-15, LIEU-12), ou nul.
     *
     * @param TTarget $target
     */
    public function auditScope(object $target): ?object;
}
