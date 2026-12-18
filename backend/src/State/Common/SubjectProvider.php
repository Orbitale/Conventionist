<?php

declare(strict_types=1);

namespace App\State\Common;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Common\Access;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lecture préalable d'une opération d'**écriture** : l'entité désignée par `{id}`, telle que la
 * règle d'accès de l'opération la nomme (`Access::SUBJECTS`). Un `PUT` ou un `DELETE` sur un
 * identifiant inconnu répond ainsi 404 ; l'autorisation est décidée ensuite par le voter, sur ce
 * même objet (SEC-02), puis le processor le retrouve dans l'unité de travail.
 *
 * @implements ProviderInterface<object>
 */
final readonly class SubjectProvider implements ProviderInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?object
    {
        $class = self::subjectClass($operation);
        $id = Operations::uuid($uriVariables);

        return null === $class || null === $id ? null : $this->em->find($class, $id);
    }

    /**
     * @return class-string|null
     */
    public static function subjectClass(Operation $operation): ?string
    {
        $security = $operation instanceof HttpOperation ? (string) $operation->getSecurity() : '';
        if (1 !== preg_match("/is_granted\\('([A-Z_]+)', request\\.attributes\\.get\\('id'\\)\\)/", $security, $match)) {
            return null;
        }
        $entity = Access::SUBJECTS[$match[1]] ?? null;
        $class = null === $entity ? null : 'App\\Entity\\'.$entity;

        return null !== $class && class_exists($class) ? $class : null;
    }

    /**
     * Entité d'une opération dont le droit a déjà été vérifié.
     *
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $uriVariables
     *
     * @return T
     */
    public function require(string $class, array $uriVariables, string $name = 'id'): object
    {
        $id = Operations::uuid($uriVariables, $name);
        $entity = null === $id ? null : $this->em->find($class, $id);

        return $entity ?? throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('Not Found');
    }
}
