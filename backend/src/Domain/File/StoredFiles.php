<?php

declare(strict_types=1);

namespace App\Domain\File;

use App\ApiResource\Common\StoredFileInfo;
use App\Entity\BadgeType;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Event;
use App\Entity\InstanceSettings;
use App\Entity\StoredFile;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueMap;
use App\Security\Demo\DemoMode;
use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\RateLimit\RateLimitGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Service de fichiers (SEC-10), commun à tous les domaines :
 *
 *     // processor de `uploadVenueFile`, `uploadEventFile`, du logo d'instance…
 *     $file = $this->files->receive($request, StoredFilePurpose::EventCover, event: $event, uploadedBy: $user);
 *     return StoredFiles::info($file);
 *
 * `receive()` lit le champ multipart `file`, vérifie le poids et le type réel, refuse les dimensions
 * excessives avant décodage, réencode l'image (métadonnées supprimées), applique le quota de
 * 200 Mo du lieu ou de l'évènement sous verrou, écrit le fichier sous un nom aléatoire et crée la
 * ligne `StoredFile` (validée en base au retour). Erreurs : 422 sur le champ `file`
 * (`file.missing`, `file.too_large`, `file.unsupported_type`, `file.dimensions_too_large`,
 * `file.invalid_image`), 409 `quota_exceeded`, 429 au-delà de 60 envois par heure et par compte.
 *
 * L'appelant a déjà vérifié le droit d'écrire sur le lieu ou l'évènement. La lecture passe par
 * `getFile` (voter `FILE_READ`, `FileAccess`).
 */
final readonly class StoredFiles
{
    /** 200 Mo par lieu et par évènement. */
    public const int QUOTA_BYTES = 200 * 1024 * 1024;
    public const string FIELD = 'file';

    public function __construct(
        private EntityManagerInterface $em,
        private FileStorage $storage,
        private ImageSanitizer $sanitizer,
        private ClockInterface $clock,
        private DemoMode $demo,
        private RateLimitGuard $rateLimit,
    ) {
    }

    /**
     * Reçoit le fichier du champ `file` d'une requête `multipart/form-data`.
     */
    public function receive(Request $request, StoredFilePurpose $purpose, ?Venue $venue = null, ?Event $event = null, ?User $uploadedBy = null): StoredFile
    {
        // Avant tout décodage : réencoder une image coûte cher (SEC-09).
        if (null !== $uploadedBy) {
            $this->rateLimit->consume('file_upload_account', $this->rateLimit->accountKey($uploadedBy));
        }
        $upload = $request->files->get(self::FIELD);
        if (!$upload instanceof UploadedFile) {
            // Au-delà de `post_max_size`, PHP vide la requête : le fichier semble absent alors qu'il est trop lourd.
            $tooLarge = 0 === $request->files->count() && (int) $request->headers->get('Content-Length', '0') > ImageSanitizer::MAX_BYTES;
            Violations::fail([self::FIELD => $tooLarge ? ImageRejected::TOO_LARGE : ImageRejected::MISSING]);
        }
        if (!$upload->isValid()) {
            $tooLarge = \in_array($upload->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true);
            Violations::fail([self::FIELD => $tooLarge ? ImageRejected::TOO_LARGE : ImageRejected::MISSING]);
        }

        return $this->storeFromPath($upload->getPathname(), $purpose, $venue, $event, $uploadedBy);
    }

    /**
     * Même traitement à partir d'un fichier local (données d'exemple, tests, import).
     */
    public function storeFromPath(string $path, StoredFilePurpose $purpose, ?Venue $venue = null, ?Event $event = null, ?User $uploadedBy = null): StoredFile
    {
        if (null !== $venue && null !== $event) {
            throw new \LogicException('Un fichier est rattaché à un lieu ou à un évènement, jamais aux deux.');
        }
        try {
            $image = $this->sanitizer->sanitize($path, $this->demo->isEnabled() ? ImageSanitizer::MAX_BYTES_DEMO : ImageSanitizer::MAX_BYTES);
        } catch (ImageRejected $rejected) {
            Violations::fail([self::FIELD => $rejected->violationCode]);
        }

        return $this->persist($image->bytes, $image->mimeType, $image->width, $image->height, $purpose, $venue, $event, $uploadedBy);
    }

    /**
     * Copie d'un fichier (dupliquer un lieu ou un plan **copie** le fichier, SEC-10), rattachée à
     * `$venue` ou `$event` et soumise à son quota. À appeler dans la transaction de la duplication ;
     * si celle-ci échoue, l'appelant efface le contenu des copies déjà faites (`deleteContents()`).
     */
    public function copy(StoredFile $source, ?Venue $venue = null, ?Event $event = null, ?User $uploadedBy = null): StoredFile
    {
        $this->lockOwner($venue, $event);
        $this->ensureQuota($source->size, $venue, $event);

        $name = $this->storage->write($this->storage->read($source->storageName));
        $copy = new StoredFile($name, $source->purpose, $source->mimeType, $source->width, $source->height, $source->size, $this->clock->now());
        $copy->venue = $venue;
        $copy->event = $event;
        $copy->uploadedBy = $uploadedBy;
        try {
            $this->em->persist($copy);
            // Écrite tout de suite : le quota de la copie suivante doit compter celle-ci.
            $this->em->flush();
        } catch (\Throwable $error) {
            $this->storage->delete($name);
            throw $error;
        }

        return $copy;
    }

    /**
     * Supprime la ligne d'un fichier que plus rien ne référence, dans la transaction de l'appelant.
     * Le contenu n'est effacé du disque qu'**après** la validation, par `deleteContents()` avec le
     * nom rendu ici : une transaction annulée ne perd aucun fichier.
     *
     * @return string nom de stockage à passer à `deleteContents()` une fois la transaction validée
     */
    public function remove(StoredFile $file): string
    {
        $this->em->remove($file);

        return $file->storageName;
    }

    /**
     * Comme `remove()`, si le fichier n'est plus référencé par aucun plan, évènement, badge ni
     * réglage. `$ignoring` : objets en cours de suppression ou de modification, à ne pas compter.
     *
     * @param list<object> $ignoring
     *
     * @return string|null nom de stockage à effacer après validation, ou nul si le fichier reste
     */
    public function removeIfUnreferenced(StoredFile $file, array $ignoring = []): ?string
    {
        return $this->isReferenced($file, $ignoring) ? null : $this->remove($file);
    }

    /**
     * @param list<object> $ignoring
     */
    public function isReferenced(StoredFile $file, array $ignoring = []): bool
    {
        foreach ([[VenueMap::class, 'image'], [Event::class, 'cover'], [BadgeType::class, 'logo']] as [$class, $field]) {
            $qb = $this->em->createQueryBuilder()->select('COUNT(x.id)')->from($class, 'x')->where(\sprintf('x.%s = :file', $field))->setParameter('file', $file);
            $ignored = array_values(array_filter($ignoring, static fn (object $o): bool => $o instanceof $class));
            if ([] !== $ignored) {
                $qb->andWhere('x NOT IN (:ignored)')->setParameter('ignored', $ignored);
            }
            if ((int) $qb->getQuery()->getSingleScalarResult() > 0) {
                return true;
            }
        }

        $logo = (int) $this->em->createQueryBuilder()->select('COUNT(s)')->from(InstanceSettings::class, 's')
            ->where('s.logoFileId = :id')->setParameter('id', $file->id, 'uuid')->getQuery()->getSingleScalarResult();

        return $logo > 0;
    }

    /**
     * Octets stockés pour un lieu ou un évènement (quota).
     */
    public function usedBytes(?Venue $venue, ?Event $event): int
    {
        $qb = $this->em->createQueryBuilder()->select('COALESCE(SUM(f.size), 0)')->from(StoredFile::class, 'f');
        if (null !== $venue) {
            $qb->where('f.venue = :owner')->setParameter('owner', $venue);
        } elseif (null !== $event) {
            $qb->where('f.event = :owner')->setParameter('owner', $event);
        } else {
            return 0;
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Efface du disque le contenu d'un fichier dont la ligne vient d'être supprimée par l'appelant.
     */
    public function deleteContents(string $storageName): void
    {
        $this->storage->delete($storageName);
    }

    public function contents(StoredFile $file): string
    {
        return $this->storage->read($file->storageName);
    }

    public function path(StoredFile $file): string
    {
        return $this->storage->path($file->storageName);
    }

    public static function info(StoredFile $file): StoredFileInfo
    {
        return new StoredFileInfo($file->id, $file->mimeType, $file->width, $file->height, $file->size);
    }

    private function persist(string $bytes, string $mimeType, int $width, int $height, StoredFilePurpose $purpose, ?Venue $venue, ?Event $event, ?User $uploadedBy): StoredFile
    {
        $name = null;
        try {
            return Transaction::run($this->em, function () use ($bytes, $mimeType, $width, $height, $purpose, $venue, $event, $uploadedBy, &$name): StoredFile {
                // Le quota est vérifié sous verrou de ligne : deux envois simultanés ne le dépassent pas.
                $this->lockOwner($venue, $event);
                $this->ensureQuota(\strlen($bytes), $venue, $event);

                $name = $this->storage->write($bytes);
                $file = new StoredFile($name, $purpose, $mimeType, $width, $height, \strlen($bytes), $this->clock->now());
                $file->venue = $venue;
                $file->event = $event;
                $file->uploadedBy = $uploadedBy;
                $this->em->persist($file);

                return $file;
            });
        } catch (\Throwable $error) {
            if (null !== $name) {
                $this->storage->delete($name);
            }
            throw $error;
        }
    }

    private function lockOwner(?Venue $venue, ?Event $event): void
    {
        $connection = $this->em->getConnection();
        if (!$connection->isTransactionActive()) {
            return;
        }
        $found = match (true) {
            null !== $venue => $connection->fetchOne('SELECT id FROM venue WHERE id = :id FOR UPDATE', ['id' => $venue->id->toRfc4122()]),
            null !== $event => $connection->fetchOne('SELECT id FROM event WHERE id = :id FOR UPDATE', ['id' => $event->id->toRfc4122()]),
            default => true,
        };
        if (false === $found) {
            // Supprimé pendant l'envoi.
            throw new NotFoundHttpException('Not Found');
        }
    }

    private function ensureQuota(int $added, ?Venue $venue, ?Event $event): void
    {
        if (null === $venue && null === $event) {
            return;
        }
        $used = $this->usedBytes($venue, $event);
        if ($used + $added > self::QUOTA_BYTES) {
            throw ApiProblemException::conflict('quota_exceeded', 'Quota de fichiers dépassé.', ['quotaBytes' => self::QUOTA_BYTES, 'usedBytes' => $used]);
        }
    }
}
