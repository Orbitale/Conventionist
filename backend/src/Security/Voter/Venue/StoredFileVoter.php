<?php

declare(strict_types=1);

namespace App\Security\Voter\Venue;

use App\Domain\File\FileAccess;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\StoredFile;
use App\Entity\User;
use App\Security\Voter\AccountVoter;
use App\Security\Voter\ObjectVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * `FILE_READ` (SEC-10) : un fichier public est lisible par tous, sans session ; un fichier privé
 * n'est servi qu'aux habilités de l'objet qui le référence :
 *  - fond de plan : `MAP_READ` sur un plan qui l'utilise (GL ; GE et organisateur autorisé si le
 *    plan est publié, SEC-21) ; image pas encore utilisée : `VENUE_MANAGE` sur son lieu ;
 *  - couverture d'évènement, logo de badge : `EVENT_READ` sur son évènement (GE) ;
 *  - logo d'instance qui n'est plus le logo courant : super-administrateur.
 *
 * @extends ObjectVoter<StoredFile>
 */
final class StoredFileVoter extends ObjectVoter
{
    public const string READ = 'FILE_READ';

    public function __construct(private readonly FileAccess $access, private readonly Security $security)
    {
    }

    protected function attributes(): array
    {
        return [self::READ];
    }

    protected function subjectClass(): string
    {
        return StoredFile::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if ($this->access->isPublic($subject)) {
            return true;
        }
        if (null === $user) {
            return false;
        }

        if (StoredFilePurpose::MapBackground === $subject->purpose) {
            $maps = $this->access->mapsUsing($subject);
            foreach ($maps as $map) {
                if ($this->security->isGranted(MapVoter::READ, $map)) {
                    return true;
                }
            }

            return [] === $maps && null !== $subject->venue && $this->security->isGranted(VenueVoter::MANAGE, $subject->venue);
        }
        if (null !== $subject->event) {
            return $this->security->isGranted('EVENT_READ', $subject->event);
        }

        return $this->security->isGranted(AccountVoter::INSTANCE_ADMIN);
    }
}
