import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { createTestDatabase, DRIVER_KINDS, type TestDatabase } from '#lib/server/db/testing.ts';
import { openNodeSqlite } from '#lib/server/db/node-sqlite-driver.ts';
import { loadMigrations, migrate, schemaVersion, type Migration } from './driver.ts';

describe('loadMigrations', () => {
	it('loads the shared SQL files in order', () => {
		const migrations = loadMigrations();
		expect(migrations[0]).toMatchObject({ version: 1, name: '0001-init.sql' });
		expect(migrations.map((m) => m.version)).toEqual(migrations.map((_, i) => i + 1));
	});

	it('rejects badly named or non contiguous files', () => {
		expect(() => loadMigrations({ '/database/migrations/init.sql': '' })).toThrow(
			'Invalid migration'
		);
		expect(() => loadMigrations({ '/database/migrations/0002-x.sql': '' })).toThrow('numbered 1');
	});
});

describe('migrate', () => {
	const migrations: Migration[] = [
		{ version: 1, name: '0001-a.sql', sql: 'CREATE TABLE a (id TEXT PRIMARY KEY);' },
		{ version: 2, name: '0002-b.sql', sql: 'CREATE TABLE b (id TEXT PRIMARY KEY);' }
	];

	it('applies pending migrations once and tracks PRAGMA user_version', async () => {
		const db = openNodeSqlite(':memory:');
		await expect(migrate(db, migrations.slice(0, 1))).resolves.toBe(1);
		await expect(migrate(db, migrations)).resolves.toBe(2);
		await expect(migrate(db, migrations)).resolves.toBe(2);
		expect(await schemaVersion(db)).toBe(2);
		db.close();
	});

	it('rolls back a failing migration', async () => {
		const db = openNodeSqlite(':memory:');
		const broken = [
			{ version: 1, name: '0001-x.sql', sql: 'CREATE TABLE x (id TEXT); INVALID SQL;' }
		];
		await expect(migrate(db, broken)).rejects.toThrow();
		expect(await schemaVersion(db)).toBe(0);
		expect(await db.query("SELECT name FROM sqlite_master WHERE name = 'x'")).toEqual([]);
		db.close();
	});

	it('refuses a database newer than the application', async () => {
		const db = openNodeSqlite(':memory:');
		await migrate(db, migrations);
		await expect(migrate(db, migrations.slice(0, 1))).rejects.toThrow('newer');
		db.close();
	});
});

describe.each(DRIVER_KINDS)('driver (%s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createTestDatabase(kind);
		await db.exec('CREATE TABLE t (id INTEGER PRIMARY KEY, label TEXT)');
	});

	afterEach(() => db.close());

	it('runs queries with positional parameters', async () => {
		await expect(db.run('INSERT INTO t (label) VALUES (?), (?)', ['a', null])).resolves.toEqual({
			changes: 2
		});
		expect(await db.query('SELECT id, label FROM t ORDER BY id')).toEqual([
			{ id: 1, label: 'a' },
			{ id: 2, label: null }
		]);
		expect(await db.get('SELECT label FROM t WHERE id = ?', [1])).toEqual({ label: 'a' });
		expect(await db.get('SELECT label FROM t WHERE id = ?', [42])).toBeUndefined();
	});

	it('commits transactions and rolls them back on error', async () => {
		await db.transaction(async (tx) => {
			await tx.run("INSERT INTO t (label) VALUES ('kept')");
		});
		await expect(
			db.transaction(async (tx) => {
				await tx.run("INSERT INTO t (label) VALUES ('lost')");
				throw new Error('abort');
			})
		).rejects.toThrow('abort');
		expect(await db.query('SELECT label FROM t')).toEqual([{ label: 'kept' }]);
	});

	it('serialises concurrent transactions', async () => {
		const slow = db.transaction(async (tx) => {
			await tx.run("INSERT INTO t (label) VALUES ('first')");
			await new Promise((resolve) => setTimeout(resolve, 10));
			throw new Error('rollback');
		});
		const other = db.run("INSERT INTO t (label) VALUES ('second')");
		await expect(slow).rejects.toThrow('rollback');
		await other;
		expect(await db.query('SELECT label FROM t')).toEqual([{ label: 'second' }]);
	});

	it('enforces foreign keys', async () => {
		await expect(
			db.run("INSERT INTO floors (id, name, venue_id) VALUES ('f', 'F', 'missing')")
		).rejects.toThrow(/FOREIGN KEY/);
	});
});
