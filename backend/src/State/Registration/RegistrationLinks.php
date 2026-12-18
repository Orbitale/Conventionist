<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Entity\SignedLink;
use App\Security\SignedLink\SignedLinks;
use App\Security\Token\OpaqueToken;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lien signé d'une **inscription** pour un ou plusieurs usages (SEC-17). Tout autre jeton —
 * inconnu, d'une candidature, d'un autre usage, expiré, révoqué, déjà utilisé — reçoit le même
 * 400 `invalid_token` et compte **un** essai invalide.
 */
final readonly class RegistrationLinks
{
    public function __construct(private EntityManagerInterface $em, private SignedLinks $links)
    {
    }

    /**
     * @return array{SignedLink, Registration}
     */
    public function open(#[\SensitiveParameter] string $token, SignedLinkPurpose ...$accepted): array
    {
        $known = OpaqueToken::isWellFormed($token) ? $this->em->getRepository(SignedLink::class)->findOneBy(['tokenHash' => OpaqueToken::hash($token)]) : null;
        $registration = $known?->registration;
        if (null === $known || null === $registration || !\in_array($known->purpose, $accepted, true)) {
            // Refus et décompte par le service commun : on lui demande l'usage que ce lien n'a pas.
            $this->links->resolve($token, SignedLinkPurpose::Manage === $known?->purpose ? SignedLinkPurpose::Confirm : SignedLinkPurpose::Manage);

            throw new \LogicException('Un lien d\'un autre usage ne peut pas être accepté.');
        }

        return [$this->links->resolve($token, $known->purpose), $registration];
    }
}
