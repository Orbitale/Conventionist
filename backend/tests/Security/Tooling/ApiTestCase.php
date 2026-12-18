<?php

declare(strict_types=1);

namespace App\Tests\Security\Tooling;

use App\Domain\File\FileStorage;
use App\Security\Password\InMemoryCompromisedPasswordChecker;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

/**
 * Base des tests d'API : horloge fixée (RT-09), client `ApiTester`, e-mails capturés.
 */
abstract class ApiTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    public const string NOW = '2027-03-20 10:00:00';

    protected ApiTester $api;

    protected function setUp(): void
    {
        parent::setUp();
        static::mockTime(new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')));
        InMemoryCompromisedPasswordChecker::resetState();
        $this->api = new ApiTester(static::createClient());
        // Fichiers envoyés : un dossier par agent (à côté de son cache). Le dossier par défaut est commun
        // à tout l'arbre, où un autre agent crée et efface des fichiers pendant nos tests.
        static::getContainer()->set(FileStorage::class, new FileStorage(self::storageDirectory()));
    }

    protected function tearDown(): void
    {
        UploadFixtures::cleanUp();
        parent::tearDown();
    }

    protected static function storageDirectory(): string
    {
        return static::getContainer()->getParameter('kernel.cache_dir').'/test-storage';
    }

    /**
     * @return list<Email> e-mails émis depuis le début du test (file d'envoi comprise)
     */
    protected function emails(): array
    {
        $emails = [];
        foreach (self::getMailerMessages() as $message) {
            if ($message instanceof Email) {
                $emails[] = $message;
            }
        }

        return $emails;
    }

    /**
     * Jeton du lien contenu dans le dernier e-mail envoyé à cette adresse.
     */
    protected function tokenMailedTo(string $address, string $page): string
    {
        foreach (array_reverse($this->emails()) as $email) {
            if ($address !== $email->getTo()[0]->getAddress()) {
                continue;
            }
            if (1 === preg_match('~/'.preg_quote($page, '~').'#token=([A-Za-z0-9_.%-]+)~', (string) $email->getTextBody(), $m)) {
                return rawurldecode($m[1]);
            }
        }

        self::fail(\sprintf('Aucun e-mail à %s ne contient de lien « %s ».', $address, $page));
    }

    protected static function assertStatus(int $expected, ApiTester $api, string $message = ''): void
    {
        $response = $api->client->getResponse();
        self::assertSame($expected, $response->getStatusCode(), $message."\n".substr((string) $response->getContent(), 0, 1500));
    }
}
