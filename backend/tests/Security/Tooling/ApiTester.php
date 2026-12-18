<?php

declare(strict_types=1);

namespace App\Tests\Security\Tooling;

use App\Account\Session\Transport;
use App\Entity\AuthSession;
use App\Entity\TotpCredential;
use App\Entity\User;
use App\Security\Session\SessionCookie;
use App\Security\Token\OpaqueToken;
use App\Security\Token\SecretKey;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Client d'API des tests : construit les requêtes comme le font le site (cookie, `Origin`,
 * `X-Conventionist-Client: web`) et l'application (`Authorization: Bearer`,
 * `X-Conventionist-Client: app`), et fabrique comptes et sessions directement en base.
 *
 *     $api = new ApiTester(static::createClient());
 *     $user = $api->createUser('ana@example.test');
 *     $api->as($user)->post('/api/me/change-password', ['password' => '…']);
 */
final class ApiTester
{
    public const string PASSWORD = 'Tr0ubadour-Nuage-Vert-42';
    public const string ORIGIN = 'http://localhost';
    public const string TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private ?string $token = null;
    private Transport $transport = Transport::App;
    private static ?string $passwordHash = null;

    public function __construct(public readonly KernelBrowser $client)
    {
        $client->disableReboot();
    }

    public function em(): EntityManagerInterface
    {
        $em = Services::get($this->client->getContainer(), EntityManagerInterface::class, 'doctrine.orm.entity_manager');

        return $em;
    }

    /**
     * @param list<string> $roles
     */
    public function createUser(string $email, array $roles = [], bool $verified = true, string $displayName = 'Compte de test', bool $totp = false, bool $demo = false): User
    {
        $now = Clock::get()->now();
        $user = new User($email, $displayName, 'fr', $now);
        $user->setPassword($this->passwordHash());
        $user->setDemo($demo);
        if ($verified) {
            $user->markVerified($now);
        }
        foreach ($roles as $role) {
            $user->grantRole($role);
        }
        $this->em()->persist($user);
        $this->em()->flush();
        if ($totp) {
            $this->enableTotp($user);
        }

        return $user;
    }

    public function enableTotp(User $user): void
    {
        $user = $this->em()->find(User::class, $user->getId()) ?? $user;
        $key = Services::get($this->client->getContainer(), SecretKey::class);
        $credential = new TotpCredential($user, $key->encrypt('totp-secret', self::TOTP_SECRET), Clock::get()->now());
        $credential->enable(Clock::get()->now(), []);
        $this->em()->persist($credential);
        $this->em()->flush();
    }

    public static function totpCode(?int $timestamp = null): string
    {
        return TOTP::createFromSecret(self::TOTP_SECRET)->at(max(0, $timestamp ?? Clock::get()->now()->getTimestamp()));
    }

    /**
     * Ouvre une session directement en base (sans passer par la connexion) et renvoie son jeton.
     */
    public function openSession(User $user, Transport $transport = Transport::App, ?\DateTimeImmutable $createdAt = null, bool $recentAuth = true): string
    {
        // Le noyau réinitialise l'unité de travail entre deux requêtes : on repart de l'entité gérée.
        $user = $this->em()->find(User::class, $user->getId()) ?? $user;
        $token = OpaqueToken::generate();
        $session = new AuthSession($user, OpaqueToken::hash($token), $transport, 'Test', $createdAt ?? Clock::get()->now());
        if (!$recentAuth) {
            $session->markReauthenticated(null);
        }
        $this->em()->persist($session);
        $this->em()->flush();

        return $token;
    }

    /**
     * Les requêtes suivantes sont faites par ce compte (nouvelle session), par ce transport.
     */
    public function as(User $user, Transport $transport = Transport::App, bool $recentAuth = true): self
    {
        return $this->withToken($this->openSession($user, $transport, null, $recentAuth), $transport);
    }

    public function withToken(?string $token, Transport $transport = Transport::App): self
    {
        $this->token = $token;
        $this->transport = $transport;

        return $this;
    }

    public function anonymous(Transport $transport = Transport::App): self
    {
        return $this->withToken(null, $transport);
    }

    /**
     * Relit une entité en base (l'unité de travail est réinitialisée entre deux requêtes).
     *
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    public function reload(object $entity): object
    {
        $em = $this->em();
        $id = $em->getClassMetadata($entity::class)->getIdentifierValues($entity);
        $em->clear();
        $fresh = $em->find($entity::class, $id);
        \assert($fresh instanceof $entity);

        return $fresh;
    }

    public function token(): ?string
    {
        return $this->token;
    }

    /**
     * @param array<string, mixed>|null   $json
     * @param array<string, string|null>  $headers en-têtes ajoutés ou retirés (valeur nulle)
     * @param array<string, UploadedFile> $files   fichiers joints : la requête part alors en `multipart/form-data`, `$json` donnant les champs de formulaire
     */
    public function request(string $method, string $uri, ?array $json = null, array $headers = [], array $files = []): Response
    {
        $this->client->getCookieJar()->clear();
        $server = ['HTTP_ACCEPT' => 'application/ld+json', 'HTTP_X_CONVENTIONIST_CLIENT' => $this->transport->value];
        if (Transport::Web === $this->transport) {
            $server['HTTP_ORIGIN'] = self::ORIGIN;
            $server['HTTPS'] = 'on';
            if (null !== $this->token) {
                $this->client->getCookieJar()->set(new Cookie(SessionCookie::NAME, $this->token, null, '/', 'localhost', true));
            }
        } elseif (null !== $this->token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$this->token;
        }
        if (!\in_array($method, ['GET', 'HEAD'], true)) {
            $server['CONTENT_TYPE'] = [] === $files ? 'application/json' : 'multipart/form-data; boundary=conventionist-test';
        }
        foreach ($headers as $name => $value) {
            $key = 'Content-Type' === $name ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $name));
            if (null === $value) {
                unset($server[$key]);
            } else {
                $server[$key] = $value;
            }
        }

        if ([] !== $files) {
            $this->client->request($method, $uri, $json ?? [], $files, $server);

            return $this->client->getResponse();
        }

        $content = \in_array($method, ['GET', 'HEAD'], true) ? null : json_encode($json ?? new \stdClass(), \JSON_THROW_ON_ERROR);
        $this->client->request($method, $uri, [], [], $server, $content);

        return $this->client->getResponse();
    }

    /**
     * @param array<string, string|null> $headers
     */
    public function get(string $uri, array $headers = []): Response
    {
        return $this->request('GET', $uri, null, $headers);
    }

    /**
     * @param array<string, mixed>       $json
     * @param array<string, string|null> $headers
     */
    public function post(string $uri, array $json = [], array $headers = []): Response
    {
        return $this->request('POST', $uri, $json, $headers);
    }

    /**
     * @param array<string, mixed> $json
     */
    public function put(string $uri, array $json = []): Response
    {
        return $this->request('PUT', $uri, $json);
    }

    public function delete(string $uri): Response
    {
        return $this->request('DELETE', $uri);
    }

    /**
     * Envoi `multipart/form-data` (champ `file` par défaut). `$file` : un `UploadedFile`, ou une
     * description d'`UploadFixtures` (`png:16x16`, `text:…`).
     *
     * @param array<string, string|null> $headers
     */
    public function upload(string $uri, UploadedFile|string $file = 'png:16x16', string $field = 'file', array $headers = []): Response
    {
        return $this->request('POST', $uri, null, $headers, [$field => \is_string($file) ? UploadFixtures::file($file) : $file]);
    }

    /**
     * Lecture d'un contenu binaire (image, PDF, CSV) : `Accept` libre, corps brut dans `content()`.
     *
     * @param array<string, string|null> $headers
     */
    public function download(string $uri, array $headers = []): Response
    {
        return $this->request('GET', $uri, null, $headers + ['Accept' => '*/*']);
    }

    /**
     * Corps brut de la dernière réponse, y compris pour un fichier servi en flux.
     */
    public function content(): string
    {
        $response = $this->client->getResponse();
        if ($response instanceof BinaryFileResponse) {
            return (string) file_get_contents($response->getFile()->getPathname());
        }

        return (string) $response->getContent();
    }

    /**
     * Vrai si la dernière réponse est du JSON (faux pour une image, un PDF, un CSV, un corps vide).
     */
    public function isJson(): bool
    {
        $response = $this->client->getResponse();

        return '' !== (string) $response->getContent() && str_contains((string) $response->headers->get('Content-Type'), 'json');
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        $content = (string) $this->client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        /** @var array<string, mixed> $data */
        $data = (array) json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        return $data;
    }

    /**
     * Champ de premier niveau du corps JSON, attendu comme chaîne.
     */
    public function string(string $key): string
    {
        $value = $this->json()[$key] ?? null;
        if (!\is_string($value)) {
            throw new \LogicException(\sprintf('Le champ « %s » de la réponse n\'est pas une chaîne.', $key));
        }

        return $value;
    }

    /**
     * Éléments d'une collection (`member`), ou d'un autre champ liste d'objets.
     *
     * @return list<array<string, mixed>>
     */
    public function members(string $key = 'member'): array
    {
        $items = [];
        foreach ((array) ($this->json()[$key] ?? []) as $item) {
            if (!\is_array($item)) {
                throw new \LogicException(\sprintf('« %s » ne contient pas que des objets.', $key));
            }
            /** @var array<string, mixed> $object */
            $object = $item;
            $items[] = $object;
        }

        return $items;
    }

    /**
     * Première colonne de la première ligne d'une requête SQL, en chaîne.
     *
     * @param array<string, mixed> $params
     */
    public function dbString(string $sql, array $params = []): string
    {
        $value = $this->em()->getConnection()->fetchOne($sql, $params);
        if (!\is_scalar($value)) {
            throw new \LogicException('La requête ne renvoie pas une valeur simple : '.$sql);
        }

        return (string) $value;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function dbInt(string $sql, array $params = []): int
    {
        return (int) $this->dbString($sql, $params);
    }

    public function code(): ?string
    {
        $code = $this->json()['code'] ?? null;

        return \is_string($code) ? $code : null;
    }

    private function passwordHash(): string
    {
        if (null === self::$passwordHash) {
            $hashers = Services::get($this->client->getContainer(), PasswordHasherFactoryInterface::class, 'security.password_hasher_factory');
            self::$passwordHash = $hashers->getPasswordHasher(User::class)->hash(self::PASSWORD);
        }

        return self::$passwordHash;
    }
}
