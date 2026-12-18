import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { LOCAL_USER } from '#lib/backend/context.ts';
import { openDatabase } from './index.ts';

describe('web database (DATABASE_SEED)', () => {
	let dir: string | undefined;
	afterEach(() => {
		if (dir) rmSync(dir, { recursive: true, force: true });
		dir = undefined;
	});

	it('Q-34: a seeded web database has the fixture users but no local administrator', async () => {
		dir = mkdtempSync(join(tmpdir(), 'conventionist-db-'));
		const db = await openDatabase(join(dir, 'web.db'), true);
		try {
			const users = await db.query<{ username: string }>(
				'SELECT username FROM users ORDER BY username'
			);
			expect(users.map((u) => u.username)).toEqual(['admin', 'ash', 'unvalidated', 'visitor']);
			expect(await db.get('SELECT id FROM users WHERE id = ?', [LOCAL_USER.id])).toBeUndefined();
		} finally {
			db.close();
		}
	});

	it('an unseeded database is empty and an existing one is not seeded again', async () => {
		dir = mkdtempSync(join(tmpdir(), 'conventionist-db-'));
		const path = join(dir, 'web.db');
		const empty = await openDatabase(path, false);
		expect(await empty.get('SELECT COUNT(*) AS n FROM users')).toEqual({ n: 0 });
		empty.close();
		const again = await openDatabase(path, true);
		expect(await again.get('SELECT COUNT(*) AS n FROM users')).toEqual({ n: 0 });
		again.close();
	});
});
