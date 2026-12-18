<?php

declare(strict_types=1);

namespace App\Tests\Concurrency\Task;

use App\ApiResource\Registration\RegisterToSessionInput;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SignedLink;
use App\Entity\User;
use App\Security\Token\OpaqueToken;
use App\State\Event\Api;
use App\State\Registration\RegistrationBook;
use App\Tests\Concurrency\ConcurrentTask;
use App\Tests\Security\Tooling\Services;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Une écriture sur les places d'une séance (SEC-14), selon `action` :
 *  - `account` : `user` s'inscrit à `session` pour `size` personnes ;
 *  - `email`   : demande sans compte de l'adresse `email` ;
 *  - `confirm` : confirmation par le jeton `token` ;
 *  - `resize`  : l'inscription `registration` passe à `size` personnes.
 */
final class RegistrationTask implements ConcurrentTask
{
    public function run(ContainerInterface $container, array $arguments): array
    {
        $em = Services::get($container, EntityManagerInterface::class);
        $book = Services::get($container, RegistrationBook::class);
        $size = (int) ($arguments['size'] ?? 1);

        switch ($arguments['action']) {
            case 'account':
                $session = $em->find(Session::class, Uuid::fromString((string) $arguments['session']));
                $user = $em->find(User::class, Uuid::fromString((string) $arguments['user']));
                \assert(null !== $session && null !== $user);
                $registration = Api::transaction($em, static fn (): Registration => $book->register($session, new RegisterToSessionInput('Groupe', $size), $user));

                return ['registration' => $registration->id->toRfc4122()];

            case 'email':
                $session = $em->find(Session::class, Uuid::fromString((string) $arguments['session']));
                \assert(null !== $session);
                $request = Api::transaction($em, static fn () => $book->request($session, new RegisterToSessionInput('Groupe', $size), (string) $arguments['email']));

                return ['registration' => $request->registration?->id->toRfc4122()];

            case 'confirm':
                $link = $em->getRepository(SignedLink::class)->findOneBy(['tokenHash' => OpaqueToken::hash((string) $arguments['token'])]);
                $registration = $link?->registration;
                \assert(null !== $link && null !== $registration);
                Api::transaction($em, static fn (): ?string => $book->confirm($link, $registration));

                return ['confirmed' => true];

            case 'resize':
                $registration = $em->find(Registration::class, Uuid::fromString((string) $arguments['registration']));
                \assert(null !== $registration);
                Api::transaction($em, static function () use ($book, $registration, $size): void {
                    $book->update($registration, $registration->name, $size, []);
                });

                return ['size' => $size];

            default:
                throw new \InvalidArgumentException('Action inconnue.');
        }
    }
}
