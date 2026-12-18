<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\SignedLink;
use App\Entity\Volunteer;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\SignedLink\SignedLinks;
use App\Security\Token\OpaqueToken;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lien signé d'une **candidature** (SEC-17). Le lien d'une inscription, bien que valide, y est
 * refusé comme un jeton inconnu et compte comme un essai invalide : la réponse ne révèle pas de
 * quel objet il s'agit.
 */
final readonly class VolunteerLinks
{
    public function __construct(private EntityManagerInterface $em, private SignedLinks $links, private RateLimitGuard $rateLimit)
    {
    }

    /**
     * @param SignedLinkPurpose|null $purpose nul = consultation : lien de gestion ou de confirmation
     *
     * @return array{SignedLink, Volunteer}
     */
    public function resolve(#[\SensitiveParameter] string $token, ?SignedLinkPurpose $purpose = SignedLinkPurpose::Manage): array
    {
        $purpose ??= $this->em->getRepository(SignedLink::class)->findOneBy(['tokenHash' => OpaqueToken::hash($token)])->purpose ?? SignedLinkPurpose::Manage;
        $link = $this->links->resolve($token, $purpose);
        if (null === $link->volunteer) {
            $this->rateLimit->tryConsume('invalid_link_token_ip', $this->rateLimit->clientKey());

            throw ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
        }

        return [$link, $link->volunteer];
    }
}
