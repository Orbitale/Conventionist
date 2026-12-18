import { IDBFactory } from 'fake-indexeddb';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { CurrentUser, Paginated, Venue, VenueListItem } from '#lib/types.ts';

/**
 * Demo backend (N-10): the TS commands on sql.js, persisted in a (fake) IndexedDB. Each test
 * re-imports the modules (`vi.resetModules`) to simulate a fresh page load.
 */

// Vitest resolves the browser build of sql.js, which cannot fetch its wasm file from disk.
vi.mock('sql.js', async (importOriginal) => {
	const actual = await importOriginal<typeof import('sql.js')>();
	const { readFileSync } = await import('node:fs');
	const { createRequire } = await import('node:module');
	const wasm = createRequire(import.meta.url).resolve('sql.js/dist/sql-wasm-browser.wasm');
	const wasmBinary = readFileSync(wasm).buffer as ArrayBuffer;
	return {
		default: (config: Parameters<typeof actual.default>[0]) =>
			actual.default({ ...config, wasmBinary })
	};
});

type Backend = typeof import('./index.ts');
type Persistence = typeof import('./persistence.ts');

async function pageLoad(): Promise<{ backend: Backend; persistence: Persistence }> {
	vi.resetModules();
	return { backend: await import('./index.ts'), persistence: await import('./persistence.ts') };
}

const VENUE = {
	name: 'Salle des fêtes',
	address1: '1 place de la Mairie',
	address2: null,
	state: null,
	zip_code: '43000',
	city: 'Le Puy',
	country: 'FR',
	latitude: null,
	longitude: null,
	contact_name: null,
	contact_email: null,
	contact_phone: null
};

let loaded: Persistence[] = [];

beforeEach(() => {
	vi.stubGlobal('indexedDB', new IDBFactory());
	loaded = [];
});

afterEach(async () => {
	for (const persistence of loaded) {
		await persistence.closePersistence();
	}
	vi.unstubAllGlobals();
});

async function load() {
	const page = await pageLoad();
	loaded.push(page.persistence);
	return page;
}

const venueNames = async (backend: Backend) =>
	(await backend.invoke<Paginated<VenueListItem>>('list_venues', { perPage: 100 })).items.map(
		(venue) => venue.name
	);

describe('demo backend (browser invoke)', () => {
	it('creates the database on first use, seeded with the demo data, as the local admin', async () => {
		const { backend, persistence } = await load();
		expect(await persistence.loadSnapshot()).toBeNull();

		expect(await venueNames(backend)).toContain('CPC');
		const user = await backend.invoke<CurrentUser>('current_user');
		expect(user).toMatchObject({ is_admin: true });
	});

	it('persists every write in IndexedDB and reloads it without re-seeding', async () => {
		const first = await load();
		const created = await first.backend.invoke<Venue>('create_venue', { payload: VENUE });
		expect(created.name).toBe('Salle des fêtes');
		const before = await venueNames(first.backend);
		expect(await first.persistence.loadSnapshot()).toBeInstanceOf(Uint8Array);
		await first.persistence.closePersistence();

		const second = await load();
		const after = await venueNames(second.backend);
		expect(after).toEqual(before);
		expect(after.filter((name) => name === 'CPC')).toHaveLength(1);
		expect(after).toContain('Salle des fêtes');
	});

	it('restores the demo data with reset_demo_data', async () => {
		const { backend } = await load();
		await backend.invoke('create_venue', { payload: VENUE });
		await backend.invoke('reset_demo_data');
		const names = await venueNames(backend);
		expect(names).toContain('CPC');
		expect(names).not.toContain('Salle des fêtes');
	});

	it('rejects with the backend error of the command', async () => {
		const { backend } = await load();
		await expect(backend.invoke('no_such_command')).rejects.toMatchObject({
			code: 'unknown_command'
		});
		await expect(
			backend.invoke('create_venue', { payload: { ...VENUE, name: '' } })
		).rejects.toMatchObject({ code: 'validation_failed' });
	});

	it('retries the boot after a failure (e.g. IndexedDB unavailable)', async () => {
		const factory = new IDBFactory();
		const open = vi.spyOn(factory, 'open').mockImplementationOnce(() => {
			throw new DOMException('blocked', 'SecurityError');
		});
		vi.stubGlobal('indexedDB', factory);
		const { backend } = await load();
		await expect(backend.invoke('current_user')).rejects.toThrow('blocked');
		expect(await backend.invoke<CurrentUser>('current_user')).toMatchObject({ is_admin: true });
		expect(open).toHaveBeenCalledTimes(2);
	});
});

describe('demo persistence (IndexedDB snapshot)', () => {
	it('saves and loads one binary snapshot', async () => {
		const { persistence } = await load();
		expect(await persistence.loadSnapshot()).toBeNull();
		await persistence.saveSnapshot(new Uint8Array([1, 2, 3]));
		expect(await persistence.loadSnapshot()).toEqual(new Uint8Array([1, 2, 3]));
		await persistence.saveSnapshot(new Uint8Array([4]));
		expect(await persistence.loadSnapshot()).toEqual(new Uint8Array([4]));
	});

	it('reopens the connection after it was closed or upgraded elsewhere', async () => {
		const { persistence } = await load();
		await persistence.saveSnapshot(new Uint8Array([7]));
		await persistence.closePersistence();
		expect(await persistence.loadSnapshot()).toEqual(new Uint8Array([7]));

		// Another tab deletes the database: this connection closes itself on `versionchange`.
		await new Promise<void>((resolve, reject) => {
			const request = indexedDB.deleteDatabase(persistence.IDB_NAME);
			request.onsuccess = () => resolve();
			request.onerror = () => reject(request.error);
		});
		expect(await persistence.loadSnapshot()).toBeNull();
	});

	it('closing twice or before opening is harmless', async () => {
		const { persistence } = await load();
		await persistence.closePersistence();
		await persistence.closePersistence();
		expect(await persistence.loadSnapshot()).toBeNull();
	});
});
