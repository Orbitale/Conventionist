<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\User;
use App\Security\Http\Deny;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\OfflineTokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Classe de base des voters de domaine (SEC-02) : l'accès se décide sur l'**objet réel** chargé
 * depuis la base, jamais sur un identifiant fourni par le client ni sur un rôle global seul.
 *
 *     final class EventVoter extends ObjectVoter
 *     {
 *         public const string MANAGE = 'EVENT_MANAGE';
 *
 *         protected function attributes(): array { return [self::MANAGE]; }
 *         protected function subjectClass(): string { return Event::class; }
 *
 *         protected function grants(string $attribute, object $subject, ?User $user): bool
 *         {
 *             return null !== $user && $this->managers->isManager($subject, $user);
 *         }
 *     }
 *
 * Sujet (convention de docs/API-CONTRACT.md §2) : la règle d'une opération passe l'**identifiant**
 * de la variable d'URI — `is_granted('EVENT_MANAGE', request.attributes.get('id'))`. La classe de
 * base charge l'objet réel (`subjectClass()`) ; un identifiant inconnu est refusé et l'opération
 * répond **404**. Un provider ou un processor peut aussi passer l'entité déjà chargée.
 *
 * `grants()` porte la règle contextuelle seule (remonter la chaîne de propriété côté serveur). La
 * classe de base ajoute :
 *  - `$user` vaut nul pour un anonyme **et** pour un compte inactif (non vérifié, désactivé,
 *    supprimé) : ses droits contextuels restent enregistrés mais inopérants (ROL-07) ;
 *  - le super-administrateur avec second facteur actif est autorisé à tout (ROL-06) et ses
 *    écritures sur un objet qu'il ne gère pas sont journalisées (`super_admin.override`) ;
 *    surcharger `superAdminMayOverride()` pour l'exclure d'un attribut (par exemple la lecture
 *    des notes internes de sa propre fiche).
 *
 * @template TSubject of object
 *
 * @extends Voter<string, TSubject|string>
 */
abstract class ObjectVoter extends Voter
{
    private SuperAdminOverride $superAdminOverride;
    private EntityManagerInterface $entityManager;
    private RequestStack $requestStack;

    #[Required]
    public function setVoterContext(SuperAdminOverride $superAdminOverride, EntityManagerInterface $entityManager, RequestStack $requestStack): void
    {
        $this->superAdminOverride = $superAdminOverride;
        $this->entityManager = $entityManager;
        $this->requestStack = $requestStack;
    }

    /**
     * @return list<string> attributs pris en charge (`EVENT_MANAGE`…)
     */
    abstract protected function attributes(): array;

    /**
     * @return class-string<TSubject>
     */
    abstract protected function subjectClass(): string;

    /**
     * Règle contextuelle, sans tenir compte du super-administrateur.
     *
     * @param TSubject $subject
     */
    abstract protected function grants(string $attribute, object $subject, ?User $user): bool;

    /**
     * @param TSubject $subject
     */
    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return true;
    }

    final protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, $this->attributes(), true) && (\is_string($subject) || $subject instanceof Uuid || (\is_object($subject) && is_a($subject, $this->subjectClass())));
    }

    final protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        $user = $user instanceof User && $user->isActive() ? $user : null;

        $subject = $this->resolve($subject);
        if (null === $subject) {
            // Objet inconnu : l'opération répond 404, pas 403 (voir ApiProblemListener).
            $this->requestStack->getMainRequest()?->attributes->set(Deny::SUBJECT_MISSING, true);

            return false;
        }

        if ($this->grants($attribute, $subject, $user)) {
            return true;
        }

        if ($this->superAdminOverride->applies($user) && $this->superAdminMayOverride($attribute, $subject)) {
            // Droit d'un tiers relu hors de sa session (auteur d'une invitation) : ce n'est pas lui qui agit.
            if (!$token instanceof OfflineTokenInterface) {
                $this->superAdminOverride->record($attribute, $subject);
            }

            return true;
        }

        return false;
    }

    /**
     * @return TSubject|null
     */
    private function resolve(mixed $subject): ?object
    {
        $class = $this->subjectClass();
        if ($subject instanceof $class) {
            return $subject;
        }
        if (\is_string($subject)) {
            if (!Uuid::isValid($subject)) {
                return null;
            }
            $subject = Uuid::fromString($subject);
        }

        return $subject instanceof Uuid ? $this->entityManager->find($class, $subject) : null;
    }
}
