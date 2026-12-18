<?php

declare(strict_types=1);

namespace App\State\Common;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Domain\File\FileAccess;
use App\Domain\File\ImageSanitizer;
use App\Domain\File\StoredFiles;
use App\Entity\StoredFile;
use App\Entity\VenueMap;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * `getFile` (SEC-10) : sert le contenu réencodé d'un fichier. Le droit de lire est décidé par la
 * règle de l'opération (`FILE_READ`, `StoredFileVoter`) ; ici on ne fait que construire la réponse :
 * type fixe pris en base (jamais deviné), `nosniff`, CSP bac à sable, `Content-Disposition`
 * explicite. Fichier public : `Cache-Control: public, immutable` ; privé : `private, no-store`.
 *
 * @implements ProviderInterface<object>
 */
final readonly class FileProvider implements ProviderInterface
{
    private const string PRIVATE_FLAG = '_conventionist_private_file';

    public function __construct(private EntityManagerInterface $em, private StoredFiles $files, private FileAccess $access)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?Response
    {
        $id = Operations::uuid($uriVariables);
        $file = null === $id ? null : $this->em->find(StoredFile::class, $id);
        if (null === $file) {
            return null;
        }

        $path = $this->files->path($file);
        if (!is_file($path)) {
            return null;
        }

        $response = new BinaryFileResponse($path, 200, [], false, null, false, false);
        $response->headers->set('Content-Type', $file->mimeType);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            \sprintf('%s.%s', $file->id->toRfc4122(), ImageSanitizer::EXTENSIONS[$file->mimeType] ?? 'bin'),
        ));
        if ($this->access->isPublic($file)) {
            // L'identifiant désigne un contenu qui ne change jamais (un nouvel envoi = un nouvel identifiant).
            $response->headers->set('Cache-Control', 'public, max-age=31536000, immutable');
        } else {
            $response->headers->set('Cache-Control', 'private, no-store');
            // L'image d'un plan **publié** se garde dans le cache hors ligne du compte qui a le droit de
            // la lire (HL-05 : plans affichés, avec images, y compris d'un évènement encore en
            // brouillon) ; tout autre fichier privé, non.
            if (!array_any($this->access->mapsUsing($file), static fn (VenueMap $map): bool => $map->published)) {
                $response->headers->set('X-Offline-Cache', 'deny');
            }
            Operations::request($context)->attributes->set(self::PRIVATE_FLAG, true);
        }

        return $response;
    }

    /**
     * Après l'en-tête général de l'API (`no-store`, SEC-18) : un fichier privé porte en plus `private`.
     */
    #[AsEventListener(priority: -2048)]
    public function markPrivate(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && true === $event->getRequest()->attributes->get(self::PRIVATE_FLAG) && $event->getResponse()->isSuccessful()) {
            $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
        }
    }
}
