import { migrate, schemaVersion } from '#lib/backend/driver.ts';
import { loadFixtures } from '#lib/backend/fixtures.ts';
import { openNodeSqlite, type NodeSqliteDriver } from './node-sqlite-driver.ts';

/**
 * The web target's single database connection, opened lazily on first use and migrated.
 * Environment:
 * - `DATABASE_PATH`: SQLite file (default `./conventionist.db`);
 * - `DATABASE_SEED=demo`: load `database/fixtures/demo.json` when the database is created.
 *
 * The built-in local administrator (`LOCAL_USER`) only exists in the local targets (tauri, demo):
 * the web database never gets it, seeded or not (QUIRKS-1 Q-34).
 */
let database: Promise<NodeSqliteDriver> | undefined;

/** Opens and migrates `path`; a new database is seeded with the demo fixtures when `seed`. */
export async function openDatabase(path: string, seed: boolean): Promise<NodeSqliteDriver> {
	const driver = openNodeSqlite(path);
	const isNew = (await schemaVersion(driver)) === 0;
	await migrate(driver);
	if (isNew && seed) {
		await loadFixtures(driver);
	}
	return driver;
}

export function getDatabase(): Promise<NodeSqliteDriver> {
	database ??= openDatabase(
		process.env.DATABASE_PATH || 'conventionist.db',
		process.env.DATABASE_SEED === 'demo'
	).catch((error: unknown) => {
		database = undefined;
		throw error;
	});
	return database;
}
