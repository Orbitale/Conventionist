import initSqlJs from 'sql.js';
import wasmUrl from 'sql.js/dist/sql-wasm-browser.wasm?url';
import { executeCommand } from '../commands/index.ts';
import { ensureLocalUser, localContext } from '../context.ts';
import { migrate, type SqlDriver } from '../driver.ts';
import { loadFixtures } from '../fixtures.ts';
import { loadSnapshot, saveSnapshot } from './persistence.ts';
import { createSqlJsDriver } from './sqljs-driver.ts';

/**
 * Demo backend: the TS commands running in the browser on sql.js, persisted in IndexedDB.
 * On first run the database is created from the shared migrations and seeded with the demo
 * fixtures. Same contract as Tauri's `invoke()`; errors are `BackendError`s.
 */
let backend: Promise<SqlDriver> | undefined;

async function boot(): Promise<SqlDriver> {
	const SQL = await initSqlJs({ locateFile: () => wasmUrl });
	const snapshot = await loadSnapshot();
	const database = new SQL.Database(snapshot ?? undefined);
	const driver = createSqlJsDriver(database, {
		afterWrite: () => saveSnapshot(database.export())
	});
	await migrate(driver);
	await ensureLocalUser(driver);
	if (!snapshot) {
		await loadFixtures(driver);
	}
	return driver;
}

function getBackend(): Promise<SqlDriver> {
	backend ??= boot().catch((error: unknown) => {
		backend = undefined;
		throw error;
	});
	return backend;
}

export async function invoke<T>(command: string, params: Record<string, unknown> = {}): Promise<T> {
	const db = await getBackend();
	return (await executeCommand(command, params, localContext('demo'), db)) as T;
}
