import { describe, expect, it } from 'vitest';
import { LOCAL_USER } from './context.ts';
import { loadMigrations, migrate } from './driver.ts';
import { createTestDatabase, DRIVER_KINDS } from '#lib/server/db/testing.ts';
import { openNodeSqlite } from '#lib/server/db/node-sqlite-driver.ts';

describe('migration 0003: users.password_set (QUIRKS-1 Q-07)', () => {
	it('marks the accounts with the unusable `!` password as "password not set"', async () => {
		const db = openNodeSqlite(':memory:');
		try {
			const migrations = loadMigrations();
			await migrate(db, migrations.slice(0, 2));
			const insert = `INSERT INTO users (id, username, email, roles, password, created_at, updated_at)
				VALUES (?, ?, ?, '[]', ?, '2026-01-01 00:00:00', '2026-01-01 00:00:00')`;
			await db.run(insert, ['u1', 'auto', 'auto@example.com', '!']);
			await db.run(insert, ['u2', 'real', 'real@example.com', 'scrypt$x']);
			await db.run(insert, [LOCAL_USER.id, 'local-admin', 'local@example.com', '!']);
			await migrate(db, migrations);
			expect(
				await db.query('SELECT id, password, password_set FROM users ORDER BY username')
			).toEqual([
				{ id: 'u1', password: '', password_set: 0 },
				{ id: LOCAL_USER.id, password: '!', password_set: 1 },
				{ id: 'u2', password: 'scrypt$x', password_set: 1 }
			]);
		} finally {
			db.close();
		}
	});

	it.each(DRIVER_KINDS)('defaults to 1 for new rows (%s)', async (kind) => {
		const db = await createTestDatabase(kind);
		try {
			expect(await db.get('SELECT password_set FROM users WHERE id = ?', [LOCAL_USER.id])).toEqual({
				password_set: 1
			});
		} finally {
			db.close();
		}
	});
});
