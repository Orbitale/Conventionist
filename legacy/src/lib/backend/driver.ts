/**
 * Tiny async SQL driver interface the TS commands are written against. Two implementations:
 * - `src/lib/server/db/node-sqlite-driver.ts` (`node:sqlite`, web target);
 * - `src/lib/backend/browser/sqljs-driver.ts` (sql.js, demo target).
 *
 * Placeholders are positional `?`. Values are SQLite scalars: booleans and JSON must be converted
 * by the caller (see `sql.ts` helpers).
 */
export type SqlValue = string | number | bigint | null | Uint8Array;
export type SqlParams = readonly SqlValue[];
export type Row = Record<string, SqlValue>;

export interface RunResult {
	changes: number;
}

export interface SqlDriver {
	query<T = Row>(sql: string, params?: SqlParams): Promise<T[]>;
	get<T = Row>(sql: string, params?: SqlParams): Promise<T | undefined>;
	run(sql: string, params?: SqlParams): Promise<RunResult>;
	/** Runs a script of several statements, without parameters (migrations). */
	exec(sql: string): Promise<void>;
	/**
	 * Runs `fn` in a transaction: committed when it resolves, rolled back when it throws.
	 * Nested calls join the outer transaction.
	 */
	transaction<T>(fn: (tx: SqlDriver) => Promise<T>): Promise<T>;
}

/**
 * Synchronous primitives of an SQLite binding (`node:sqlite` and sql.js are both synchronous).
 * `createDriver()` turns them into an `SqlDriver`.
 */
export interface RawConnection {
	all(sql: string, params: SqlParams): Row[];
	run(sql: string, params: SqlParams): RunResult;
	exec(sql: string): void;
}

export interface DriverHooks {
	/** Called after every committed write, outside of any transaction (sql.js persistence). */
	afterWrite?: () => void | Promise<void>;
}

/**
 * Both bindings are synchronous but the driver API is async: a transaction awaits between its
 * statements, so other callers (concurrent HTTP requests, UI calls) could interleave statements in
 * the middle of it on the single connection. A FIFO lock serialises every top-level operation; the
 * driver passed to a transaction callback runs inside the lock.
 */
export function createDriver(raw: RawConnection, hooks: DriverHooks = {}): SqlDriver {
	let queue: Promise<unknown> = Promise.resolve();

	function locked<T>(operation: () => Promise<T> | T): Promise<T> {
		const result = queue.then(operation);
		queue = result.catch(() => undefined);
		return result;
	}

	async function afterWrite(changes: number): Promise<void> {
		if (changes > 0 && hooks.afterWrite) {
			await hooks.afterWrite();
		}
	}

	const inner: SqlDriver = {
		async query<T>(sql: string, params: SqlParams = []) {
			return raw.all(sql, params) as T[];
		},
		async get<T>(sql: string, params: SqlParams = []) {
			return raw.all(sql, params)[0] as T | undefined;
		},
		async run(sql: string, params: SqlParams = []) {
			return raw.run(sql, params);
		},
		async exec(sql: string) {
			raw.exec(sql);
		},
		transaction: (fn) => fn(inner)
	};

	return {
		query: (sql, params) => locked(() => inner.query(sql, params)),
		get: (sql, params) => locked(() => inner.get(sql, params)),
		run: (sql, params) =>
			locked(async () => {
				const result = await inner.run(sql, params);
				await afterWrite(result.changes);
				return result;
			}),
		exec: (sql) =>
			locked(async () => {
				await inner.exec(sql);
				await afterWrite(1);
			}),
		transaction: (fn) =>
			locked(async () => {
				raw.exec('BEGIN IMMEDIATE');
				let result;
				try {
					result = await fn(inner);
					raw.exec('COMMIT');
				} catch (error) {
					raw.exec('ROLLBACK');
					throw error;
				}
				await afterWrite(1);
				return result;
			})
	};
}

// ---------------------------------------------------------------------------------------------
// Migrations

export interface Migration {
	version: number;
	name: string;
	sql: string;
}

/**
 * The shared migrations of `database/migrations/NNNN-name.sql`, bundled by Vite. The Rust backend
 * embeds the same files with `include_str!` + `rusqlite_migration`, which also tracks the schema
 * version with `PRAGMA user_version` (= number of applied migrations).
 */
export function loadMigrations(
	files: Record<string, string> = import.meta.glob<string>('/database/migrations/*.sql', {
		query: '?raw',
		import: 'default',
		eager: true
	})
): Migration[] {
	const migrations = Object.entries(files)
		.map(([path, sql]) => {
			const name = path.split('/').pop() ?? path;
			const match = /^(\d{4})-[\w-]+\.sql$/.exec(name);
			if (!match) {
				throw new Error(`Invalid migration file name "${name}", expected NNNN-name.sql`);
			}
			return { version: Number(match[1]), name, sql };
		})
		.sort((a, b) => a.version - b.version);
	migrations.forEach((migration, index) => {
		if (migration.version !== index + 1) {
			throw new Error(`Migration "${migration.name}" should be numbered ${index + 1}`);
		}
	});
	return migrations;
}

export async function schemaVersion(driver: SqlDriver): Promise<number> {
	const row = await driver.get<{ user_version: number }>('PRAGMA user_version');
	return Number(row?.user_version ?? 0);
}

/** Applies the pending migrations, each one in its own transaction. Returns the new version. */
export async function migrate(
	driver: SqlDriver,
	migrations: Migration[] = loadMigrations()
): Promise<number> {
	const current = await schemaVersion(driver);
	if (current > migrations.length) {
		throw new Error(
			`Database schema version ${current} is newer than this application (${migrations.length})`
		);
	}
	for (const migration of migrations.slice(current)) {
		await driver.transaction(async (tx) => {
			await tx.exec(migration.sql);
			// PRAGMA does not accept bound parameters; the version is a trusted integer.
			await tx.exec(`PRAGMA user_version = ${migration.version}`);
		});
	}
	return migrations.length;
}
