<?php

declare(strict_types=1);

namespace App\Tests\Security\Matrix;

use Doctrine\DBAL\Connection;

/**
 * Empreinte du contenu de la base, pour vérifier qu'une requête refusée n'a **rien écrit**
 * (SECURITY §3). Une seule requête SQL pour toutes les tables.
 *
 * Ne sont pas comparés : le journal d'audit et le ralentisseur de connexion (un refus peut y être
 * consigné — c'est leur rôle), et la date de dernière activité des sessions.
 */
final class DatabaseSnapshot
{
    private const array IGNORED_TABLES = ['audit_log', 'login_throttle', 'doctrine_migration_versions', 'messenger_messages', 'lock_keys', 'rate_limiter'];

    private static ?string $sql = null;

    /**
     * @return array<string, string> table => empreinte
     */
    public static function take(Connection $connection): array
    {
        if (null === self::$sql) {
            $parts = [];
            /** @var list<string> $tables */
            $tables = $connection->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY table_name");
            foreach ($tables as $table) {
                if (\in_array($table, self::IGNORED_TABLES, true)) {
                    continue;
                }
                $quoted = '"'.str_replace('"', '""', $table).'"';
                $row = 'auth_session' === $table ? "(to_jsonb(t) - 'last_active_at')::text" : 't::text';
                $parts[] = \sprintf("SELECT '%s' AS name, COUNT(*) || ':' || COALESCE(md5(string_agg(md5(%s), '' ORDER BY md5(%s))), '') AS print FROM %s t", $table, $row, $row, $quoted);
            }
            self::$sql = implode(' UNION ALL ', $parts);
        }

        /** @var array<string, string> $snapshot */
        $snapshot = $connection->fetchAllKeyValue(self::$sql);

        return $snapshot;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     *
     * @return list<string> tables modifiées
     */
    public static function changedTables(array $before, array $after): array
    {
        $changed = [];
        foreach ($before + $after as $table => $_) {
            if (($before[$table] ?? null) !== ($after[$table] ?? null)) {
                $changed[] = $table;
            }
        }

        return $changed;
    }
}
