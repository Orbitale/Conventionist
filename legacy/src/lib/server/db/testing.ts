import { ensureLocalUser, LOCAL_USER, type CommandContext } from '#lib/backend/context.ts';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import initSqlJs from 'sql.js';
import { createSqlJsDriver } from '#lib/backend/browser/sqljs-driver.ts';
import { migrate, type SqlDriver } from '#lib/backend/driver.ts';
import { formatDbDateTime } from '#lib/backend/sql.ts';
import { DEMO_FIXTURES, loadFixtures } from '#lib/backend/fixtures.ts';
import type { CurrentUser } from '#lib/types.ts';
import { openNodeSqlite } from './node-sqlite-driver.ts';

/**
 * Test helpers (never imported by application code): fresh in-memory database per test, users
 * and contexts with a fixed clock.
 */
export const FIXED_NOW = new Date(2026, 0, 15, 10, 30, 0);

export type DriverKind = 'node:sqlite' | 'sql.js';
export const DRIVER_KINDS: DriverKind[] = ['node:sqlite', 'sql.js'];

export interface TestDatabase extends SqlDriver {
	close(): void;
}

async function openDriver(kind: DriverKind): Promise<TestDatabase> {
	if (kind === 'node:sqlite') {
		return openNodeSqlite(':memory:');
	}
	// Vitest resolves the browser build of sql.js, which cannot fetch its wasm file from disk.
	const wasm = createRequire(import.meta.url).resolve('sql.js/dist/sql-wasm-browser.wasm');
	const SQL = await initSqlJs({ wasmBinary: readFileSync(wasm).buffer as ArrayBuffer });
	const database = new SQL.Database();
	return Object.assign(createSqlJsDriver(database), { close: () => database.close() });
}

/** Fresh migrated in-memory database, with the local administrator row. */
export async function createTestDatabase(kind: DriverKind = 'node:sqlite'): Promise<TestDatabase> {
	const db = await openDriver(kind);
	await migrate(db);
	await ensureLocalUser(db, FIXED_NOW);
	return db;
}

export const ADMIN: CurrentUser = {
	id: '41f63479-09b0-41a6-b411-2ec5a5f98895',
	username: 'admin',
	email: 'admin@test.localhost',
	roles: ['ROLE_USER', 'ROLE_ADMIN'],
	locale: 'fr',
	timezone: 'Europe/Paris',
	is_admin: true
};

export const OWNER: CurrentUser = {
	id: '1042e551-2d75-4ff4-bdfa-4f3046041d36',
	username: 'visitor',
	email: 'visitor@test.localhost',
	roles: ['ROLE_USER'],
	locale: 'fr',
	timezone: 'Europe/Paris',
	is_admin: false
};

export const OTHER: CurrentUser = {
	id: '071cca41-faf6-4e7a-bc0f-a9d07d9bdb0e',
	username: 'ash',
	email: 'ash@test.localhost',
	roles: ['ROLE_USER'],
	locale: 'fr',
	timezone: 'Europe/Paris',
	is_admin: false
};

/** Inserts the test users (`ADMIN`, `OWNER`, `OTHER`) with confirmed e-mails. */
export async function insertUsers(
	db: SqlDriver,
	users: CurrentUser[] = [ADMIN, OWNER, OTHER]
): Promise<void> {
	const now = formatDbDateTime(FIXED_NOW);
	for (const user of users) {
		await db.run(
			`INSERT INTO users (id, username, email, roles, password, email_confirmed_at, created_at, updated_at)
			VALUES (?, ?, ?, ?, '!', ?, ?, ?)`,
			[
				user.id,
				user.username,
				user.email,
				JSON.stringify(user.roles.filter((r) => r !== 'ROLE_USER')),
				now,
				now,
				now
			]
		);
	}
}

export function contextFor(
	user: CurrentUser | null,
	mode: CommandContext['mode'] = 'web'
): CommandContext {
	return { user, mode, now: () => FIXED_NOW };
}

export const LOCAL = contextFor(LOCAL_USER, 'tauri');

/** Fresh database loaded with `database/fixtures/demo.json` at `FIXED_NOW` (+ the local admin). */
export async function createDemoDatabase(kind: DriverKind = 'node:sqlite'): Promise<TestDatabase> {
	const db = await createTestDatabase(kind);
	await loadFixtures(db, DEMO_FIXTURES, FIXED_NOW);
	return db;
}

/** Ids of `database/fixtures/demo.json` used by the tests (fixture users: ADMIN, OWNER = visitor, OTHER = ash). */
export const DEMO = {
	users: { unvalidated: 'c96ec3dc-00e1-4410-b8ac-acecf7ee02e7' },
	venues: {
		cpc: 'ae58fc80-cf97-49b4-a7ec-6fba881dd1db',
		custom: '5bf81d94-dcec-49cb-a1d4-485b05d0c2d7'
	},
	floors: {
		rdc: '2012505d-807b-48ca-b547-5c396c00399c',
		groundFloor: '8b4822a8-6f45-4365-9de6-19a7a06cd147'
	},
	rooms: {
		hallPrincipal: '66d67ca4-3ca9-4e34-aec6-4ee0e7fc6469',
		hallJeux: '3bb3cb09-3849-41d2-a326-aafc266a6911',
		scene: 'c7e59b12-8d0c-4312-934d-eeb1e5e3adc4',
		customEntryHall: '4c1b1ef2-43f8-4aaa-8215-400a5e7d5c8a'
	},
	booths: {
		jdr1: '89bda66f-5a81-46c5-af15-554107fc8766',
		jdr2: 'c38cf5f3-a003-42f0-ba95-90160aee52c7',
		public: '51c6cc9c-f4e4-4a49-9869-50309106cf44',
		hallJeux01: '957ce373-a181-481a-819c-e5ecd30faa24',
		hallJeux02: '87a53b82-cb3c-455f-8c5b-3763f4b150fa',
		customTable: 'c04a5f37-84e8-4dd6-9a87-f504ff79b0a8'
	},
	events: {
		tdc: '322c94a8-ab40-41c6-b272-d605d03e068f',
		custom: '36b1b285-ec34-49e4-b462-93a313995cc9'
	},
	slots: {
		s0900: '28b98eb2-4fef-4587-9749-25af666c25e0',
		s1000: '11cca5a1-57f5-408c-bb2d-27cd0631fc5c',
		s1100rejected: '4ae5a1ed-8c39-4c4e-9f0a-2b4169ecabf1',
		s1200accepted: '1d508edc-2963-4014-b822-32bb771d2245',
		s1400: 'ed52861f-3cfd-47df-ac1d-ffaedf6910e8',
		concert: '29f08a4f-4c31-4735-9280-3eb103df1b9a',
		closed: 'cf377cb5-31b4-421f-85b6-31c44086aef3'
	},
	activities: {
		jeu: '5b555f8d-3fbd-4ba4-97c1-dd673b5109d6',
		visitor: '6d443a40-6c42-4ced-bb1c-a285e415a768',
		concert: 'd5ca41b2-72ac-4b48-b999-4689bee45d5f'
	},
	schedules: {
		jeuCreated: '5d079782-f013-4a81-9223-45670d4e102b',
		jeuPending: '449c8f33-1dc8-44d6-a9f3-d90aa2e06740',
		visitorPending: '6a6ab381-d2ab-4d54-9c70-c4beb58b5dce',
		rejected: '27b0dc33-d685-45db-aad6-4162f8bccc94',
		accepted: 'f166e2cf-0f87-4aff-90d8-1a7466480238',
		concert: 'e0c60354-7a9f-4a5a-93b2-66f6892008e9',
		unvalidated1: 'f3aeb57e-ea18-46f8-8221-8972c627cf49',
		unvalidated2: '377f90c8-6ad3-4110-9c3a-595c8ea5e7a3'
	}
} as const;
