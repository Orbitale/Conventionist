<?php

declare(strict_types=1);

namespace App\Tests\Security\Review;

use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\World\MatrixWorld;

/**
 * Revue de sécurité : base sur le monde complet de la matrice (associations A et B). Chaque test
 * est une attaque repoussée, ou la non-régression d'un défaut corrigé.
 */
abstract class ReviewTestCase extends ApiTestCase
{
    protected MatrixWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = MatrixWorld::build($this->api, static::getContainer());
    }

    protected function id(string $name): string
    {
        return (string) $this->world->scalar($name);
    }

    protected function actor(string $actor): ApiTester
    {
        return $this->api->as($this->world->user($actor));
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function sql(string $sql, array $params = []): void
    {
        $this->api->em()->getConnection()->executeStatement($sql, $params);
        $this->api->em()->clear();
    }

    protected function httpStatus(): int
    {
        return $this->api->client->getResponse()->getStatusCode();
    }

    protected function rawBody(): string
    {
        return (string) $this->api->client->getResponse()->getContent();
    }

    /** Invite une adresse, puis renvoie le jeton reçu par e-mail. */
    protected function inviteAs(string $actor, string $type, string $target, string $email): string
    {
        $this->actor($actor)->post('/api/invitations', ['type' => $type, 'targetId' => $target, 'email' => $email]);
        self::assertStatus(202, $this->api);
        foreach (array_reverse($this->emails()) as $mail) {
            if ($email === $mail->getTo()[0]->getAddress() && 1 === preg_match('~#token=([A-Za-z0-9_.%-]+)~', (string) $mail->getTextBody(), $m)) {
                return rawurldecode($m[1]);
            }
        }
        self::fail('Aucun lien d\'invitation reçu par '.$email.' (acteur '.$actor.', connus : '.implode(', ', Actor::all()).').');
    }
}
