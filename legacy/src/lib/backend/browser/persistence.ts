/**
 * Persists the demo's SQLite database (sql.js keeps it in memory) as one binary snapshot in
 * IndexedDB, written after every committed write.
 */
export const IDB_NAME = 'conventionist-demo';
const STORE = 'sqlite';
const KEY = 'main';

function promisify<T>(request: IDBRequest<T>): Promise<T> {
	return new Promise((resolve, reject) => {
		request.onsuccess = () => resolve(request.result);
		request.onerror = () => reject(request.error);
	});
}

let connection: Promise<IDBDatabase> | undefined;

function open(): Promise<IDBDatabase> {
	connection ??= new Promise<IDBDatabase>((resolve, reject) => {
		const request = indexedDB.open(IDB_NAME, 1);
		request.onupgradeneeded = () => request.result.createObjectStore(STORE);
		request.onsuccess = () => {
			const db = request.result;
			db.onversionchange = () => {
				db.close();
				connection = undefined;
			};
			db.onclose = () => {
				connection = undefined;
			};
			resolve(db);
		};
		request.onerror = () => reject(request.error);
	}).catch((error: unknown) => {
		connection = undefined;
		throw error;
	});
	return connection;
}

export async function loadSnapshot(): Promise<Uint8Array | null> {
	const db = await open();
	const value = await promisify(db.transaction(STORE, 'readonly').objectStore(STORE).get(KEY));
	return value instanceof Uint8Array ? value : null;
}

export async function saveSnapshot(data: Uint8Array): Promise<void> {
	const db = await open();
	const tx = db.transaction(STORE, 'readwrite');
	tx.objectStore(STORE).put(data, KEY);
	await new Promise<void>((resolve, reject) => {
		tx.oncomplete = () => resolve();
		tx.onabort = tx.onerror = () => reject(tx.error);
	});
}

export async function closePersistence(): Promise<void> {
	const current = connection;
	connection = undefined;
	(await current?.catch(() => undefined))?.close();
}
