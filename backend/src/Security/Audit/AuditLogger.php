<?php

declare(strict_types=1);

namespace App\Security\Audit;

use App\Entity\User;
use App\Security\Http\ClientAddress;
use App\Security\Session\CurrentSession;
use App\Security\Token\SecretKey;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Seul point d'écriture du journal d'audit (SEC-12).
 *
 * Les entrées sont insérées directement (hors unité de travail Doctrine) : journaliser ne valide
 * jamais une modification métier en attente. L'acteur, la session et l'adresse cliente viennent de
 * la requête en cours. `data` ne doit contenir ni mot de passe, ni jeton, ni identifiant saisi
 * lors d'un échec.
 *
 * Codes d'action : `<domaine>.<objet>.<verbe>` en minuscules (`auth.login`, `event.published`,
 * `venue.manager.added`…). Le filtre du journal (INST-07) porte sur ce code.
 */
final readonly class AuditLogger
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private CurrentSession $current,
        private ClientAddress $clientAddress,
        private SecretKey $secretKey,
    ) {
    }

    /**
     * @param object|null          $object objet concerné (entité exposant `getId()` ou une propriété publique `id`)
     * @param array<string, mixed> $data   détails publics pour un lecteur du journal
     * @param object|null          $scope  évènement ou lieu de rattachement (journaux EVT-15 / LIEU-12)
     * @param User|null            $actor  acteur, par défaut le compte de la requête en cours
     */
    public function log(string $action, ?object $object = null, array $data = [], ?object $scope = null, ?User $actor = null): void
    {
        $actor ??= $this->current->user();

        $this->connection->insert('audit_log', [
            'id' => Uuid::v7()->toRfc4122(),
            'action' => $action,
            'occurred_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            'actor_id' => $actor?->getId()->toRfc4122(),
            'actor_pseudonym' => null === $actor ? null : $this->pseudonym($actor),
            'session_id' => $this->current->session()?->getId()->toRfc4122(),
            'object_type' => null === $object ? null : self::typeOf($object),
            'object_id' => null === $object ? null : self::idOf($object),
            'scope_type' => null === $scope ? null : self::typeOf($scope),
            'scope_id' => null === $scope ? null : self::idOf($scope),
            'client_address' => $this->clientAddress->raw(),
            'data' => json_encode($data, \JSON_THROW_ON_ERROR),
            'aggregate_key' => null,
            'occurrences' => 1,
        ]);
    }

    /**
     * Échec agrégé par action, adresse cliente et heure (une ligne, un compteur).
     *
     * @param array<string, mixed> $data conservé à la première occurrence seulement
     */
    public function logFailure(string $action, array $data = []): void
    {
        $now = $this->clock->now();
        $address = $this->clientAddress->raw();
        $key = hash('sha256', implode('|', [$action, $address ?? '-', $now->format('Y-m-d H')]));

        $this->connection->executeStatement(
            'INSERT INTO audit_log (id, action, occurred_at, client_address, data, aggregate_key, occurrences)
             VALUES (:id, :action, :at, :address, :data, :key, 1)
             ON CONFLICT (aggregate_key) DO UPDATE SET occurrences = audit_log.occurrences + 1, occurred_at = EXCLUDED.occurred_at',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'action' => $action,
                'at' => $now->format('Y-m-d H:i:s'),
                'address' => $address,
                'data' => json_encode($data, \JSON_THROW_ON_ERROR),
                'key' => $key,
            ],
        );
    }

    /**
     * Pseudonyme stable d'un compte : il reste dans le journal après la suppression du compte.
     */
    public function pseudonym(User $user): string
    {
        return 'compte-'.substr($this->secretKey->fingerprint('audit-pseudonym', $user->getId()->toRfc4122()), 0, 16);
    }

    /**
     * À la suppression d'un compte : l'acteur disparaît, le pseudonyme reste.
     */
    public function forgetActor(User $user): void
    {
        $this->connection->executeStatement('UPDATE audit_log SET actor_id = NULL WHERE actor_id = :id', ['id' => $user->getId()->toRfc4122()]);
    }

    /**
     * Conservation 12 mois (SECURITY annexe A).
     */
    public function purgeOlderThan(\DateTimeImmutable $limit): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM audit_log WHERE occurred_at < :limit', ['limit' => $limit->format('Y-m-d H:i:s')]);
    }

    /**
     * Empreinte tronquée d'un identifiant saisi (échec sur un compte inexistant) : jamais l'identifiant.
     */
    public function truncatedFingerprint(string $value): string
    {
        return substr($this->secretKey->fingerprint('audit-identifier', $value), 0, 12);
    }

    public static function typeOf(object $object): string
    {
        $class = $object::class;
        $short = false === ($pos = strrpos($class, '\\')) ? $class : substr($class, $pos + 1);

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
    }

    private static function idOf(object $object): ?string
    {
        // Comptes : `getId()` ; entités de domaine : propriété publique `id`.
        $id = match (true) {
            method_exists($object, 'getId') => $object->getId(),
            property_exists($object, 'id') => get_object_vars($object)['id'] ?? null,
            default => null,
        };

        return $id instanceof Uuid ? $id->toRfc4122() : (\is_scalar($id) ? (string) $id : null);
    }
}
