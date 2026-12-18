<?php

declare(strict_types=1);

namespace App\Tests\Security\World;

use App\Account\Session\Transport;
use App\Entity\User;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTester;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Clock\Clock;

/**
 * Monde de référence de la matrice de droits : deux associations symétriques A et B et un compte
 * par acteur de SECURITY §3. Fabrique unique : `MatrixWorld::build()` exécute tous les
 * contributeurs (`tests/<Domaine>/World/<Nom>WorldContributor.php`).
 *
 * Les objets sont nommés ; un fichier de matrice les désigne par `@nom` (identifiant de l'objet,
 * ou valeur brute pour un jeton) :
 *
 *     $world->set('venueA', $venue);          // dans un contributeur
 *     params: { id: '@venueA' }               // dans un fichier de matrice
 *
 * Noms fournis par le socle (C1) : `user<ACTEUR>` pour chaque compte (`@userGL`), `venueA`,
 * `venueB`, `eventA`, `eventA2`, `eventB`, `teamA`, `teamA2`, `teamB`, et les jetons de compte
 * (`@verifyToken`, `@resetToken`…).
 */
final class MatrixWorld
{
    /** @var list<WorldContributor>|null */
    private static ?array $contributors = null;
    /** @var array<string, mixed> */
    private array $refs = [];
    /** @var array<string, array{web: ?string, app: ?string}> jetons de session par acteur */
    private array $tokens = [];

    public function __construct(public readonly ApiTester $api, public readonly ContainerInterface $container)
    {
    }

    public static function build(ApiTester $api, ContainerInterface $container): self
    {
        $world = new self($api, $container);
        foreach (self::contributors() as $contributor) {
            $contributor->build($world);
        }
        $world->em()->flush();

        return $world;
    }

    public function applyState(string $resource, string $state): void
    {
        if ('default' === $state) {
            return;
        }
        $handled = false;
        foreach (self::contributors() as $contributor) {
            $handled = $contributor->applyState($this, $resource, $state) || $handled;
        }
        if (!$handled) {
            throw new \LogicException(\sprintf('État « %s » de la ressource « %s » : aucun contributeur du monde de référence ne le met en place (WorldContributor::applyState).', $state, $resource));
        }
        $this->em()->flush();
    }

    /**
     * @return list<WorldContributor>
     */
    public static function contributors(): array
    {
        if (null === self::$contributors) {
            $contributors = [];
            $tests = \dirname(__DIR__, 2);
            foreach (glob($tests.'/*/World/*WorldContributor.php') ?: [] as $file) {
                $class = 'App\\Tests\\'.str_replace('/', '\\', substr($file, \strlen($tests) + 1, -4));
                if (!class_exists($class) || !is_subclass_of($class, WorldContributor::class)) {
                    continue;
                }
                $contributors[] = new $class();
            }
            usort($contributors, static fn (WorldContributor $a, WorldContributor $b): int => [$a->order(), $a::class] <=> [$b->order(), $b::class]);
            self::$contributors = $contributors;
        }

        return self::$contributors;
    }

    public function em(): EntityManagerInterface
    {
        return $this->api->em();
    }

    public function now(): \DateTimeImmutable
    {
        return Clock::get()->now();
    }

    public function set(string $name, mixed $value): void
    {
        if (\array_key_exists($name, $this->refs)) {
            throw new \LogicException(\sprintf('Le nom « %s » existe déjà dans le monde de référence.', $name));
        }
        $this->refs[$name] = $value;
    }

    public function has(string $name): bool
    {
        return \array_key_exists($name, $this->refs);
    }

    /**
     * Objet ou valeur nommée. Les entités sont relues dans l'unité de travail courante.
     */
    public function get(string $name): mixed
    {
        if (!\array_key_exists($name, $this->refs)) {
            throw new \LogicException(\sprintf('« @%s » n\'existe pas dans le monde de référence (noms connus : %s).', $name, implode(', ', array_keys($this->refs))));
        }
        $value = $this->refs[$name];
        if (\is_object($value) && method_exists($value, 'getId') && !$this->em()->contains($value)) {
            $value = $this->em()->find($value::class, $value->getId()) ?? $value;
        } elseif (\is_object($value) && property_exists($value, 'id') && !$this->em()->contains($value)) {
            $value = $this->em()->find($value::class, $value->id) ?? $value;
        }

        return $value;
    }

    /**
     * Valeur à placer dans une URL ou un corps : l'identifiant d'une entité, sinon la valeur.
     */
    public function scalar(string $name): string|int|bool
    {
        $value = $this->refs[$name] ?? throw new \LogicException(\sprintf('« @%s » n\'existe pas dans le monde de référence (noms connus : %s).', $name, implode(', ', array_keys($this->refs))));
        if (\is_object($value)) {
            $id = method_exists($value, 'getId') ? $value->getId() : (property_exists($value, 'id') ? $value->id : null);
            if (!$id instanceof \Stringable && !\is_string($id)) {
                throw new \LogicException(\sprintf('« @%s » n\'a pas d\'identifiant.', $name));
            }

            return (string) $id;
        }
        if (\is_scalar($value)) {
            return \is_float($value) ? (string) $value : $value;
        }

        throw new \LogicException(\sprintf('« @%s » n\'est ni une entité ni une valeur simple.', $name));
    }

    /**
     * Compte d'un acteur (nul pour les anonymes).
     */
    public function user(string $actor): User
    {
        $user = $this->get('user'.$actor);
        \assert($user instanceof User);

        return $user;
    }

    public function registerSession(string $actor, ?string $webToken, ?string $appToken): void
    {
        $this->tokens[$actor] = ['web' => $webToken, 'app' => $appToken];
    }

    /**
     * Jeton de session de l'acteur pour ce transport (nul : anonyme).
     */
    public function token(string $actor, Transport $transport): ?string
    {
        if (!\in_array($actor, Actor::all(), true)) {
            throw new \InvalidArgumentException(\sprintf('Acteur inconnu : %s', $actor));
        }

        return $this->tokens[$actor][$transport->value] ?? null;
    }
}
