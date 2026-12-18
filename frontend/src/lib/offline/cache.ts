/**
 * Cache hors ligne des lectures (docs/ARCHITECTURE.md §4.4, FS HL-01, HL-02, HL-07, SEC-15).
 *
 * IndexedDB, deux tables :
 * - `entries` : une ligne par lecture mise en cache — partition (origine exacte de l'instance +
 *   compte ou `anonyme`), URL à paramètres triés, horodatage, taille, et le corps JSON en texte ;
 * - `binaries` : la « table binaire » (images, plans), le contenu des entrées de nature `binary`.
 *
 * Ce module ne connaît ni la session ni le réseau : il range, rend, purge et plafonne. Il ne reçoit
 * jamais d'en-tête ni de jeton — seulement une URL, un type de contenu et un corps.
 * Sans IndexedDB (mode privé strict, tests Node), toutes les fonctions sont sans effet.
 */
export const ANONYMOUS = 'anonyme';
export const MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;
export const MAX_CACHE_BYTES = 30 * 1024 * 1024;
/** Une réponse plus grosse n'est pas mise en cache (elle évincerait tout le reste). */
export const MAX_ENTRY_BYTES = 8 * 1024 * 1024;

const DB_NAME = 'conventionist-offline';
const DB_VERSION = 1;
const ENTRIES = 'entries';
const BINARIES = 'binaries';

export type CachePartition = {
	/** Origine exacte de l'instance : schéma + hôte + port (FS MOB-03). */
	instance: string;
	/** Identifiant du compte, ou `anonyme` pour les données publiques. */
	account: string;
};

export type CacheEntryInfo = CachePartition & {
	key: string;
	url: string;
	storedAt: number;
	size: number;
	contentType: string;
	kind: 'json' | 'binary';
};

type StoredEntry = CacheEntryInfo & { body?: string };
type StoredBinary = { key: string; bytes: ArrayBuffer };

export type CachedResponse = {
	storedAt: number;
	contentType: string;
	/** Texte JSON, ou contenu binaire. */
	body: string | Blob;
};

/**
 * Forme canonique d'une URL d'API pour le cache : chemin + paramètres triés (par nom, puis par
 * valeur), sans origine ni fragment. `/api/x?b=2&a=1` et `/api/x?a=1&b=2` sont la même entrée.
 */
export function normalizeCacheUrl(url: string): string {
	const parsed = new URL(url, 'http://cache.invalid');
	const params = [...parsed.searchParams.entries()].sort(
		([nameA, valueA], [nameB, valueB]) => nameA.localeCompare(nameB) || valueA.localeCompare(valueB)
	);
	const query = new URLSearchParams(params).toString();
	return parsed.pathname + (query ? `?${query}` : '');
}

export function cacheKey(partition: CachePartition, url: string): string {
	return [partition.instance, partition.account, normalizeCacheUrl(url)].join('\n');
}

let database: Promise<IDBDatabase | undefined> | undefined;

function openDatabase(): Promise<IDBDatabase | undefined> {
	database ??= new Promise((resolve) => {
		if (typeof indexedDB === 'undefined') {
			resolve(undefined);
			return;
		}
		try {
			const request = indexedDB.open(DB_NAME, DB_VERSION);
			request.onupgradeneeded = () => {
				const db = request.result;
				if (!db.objectStoreNames.contains(ENTRIES)) {
					const entries = db.createObjectStore(ENTRIES, { keyPath: 'key' });
					entries.createIndex('partition', ['instance', 'account']);
					entries.createIndex('storedAt', 'storedAt');
				}
				if (!db.objectStoreNames.contains(BINARIES)) {
					db.createObjectStore(BINARIES, { keyPath: 'key' });
				}
			};
			request.onsuccess = () => {
				const db = request.result;
				// Une autre page ouvre une version plus récente : on lâche la connexion.
				db.onversionchange = () => {
					db.close();
					database = undefined;
				};
				resolve(db);
			};
			request.onerror = () => resolve(undefined);
			request.onblocked = () => resolve(undefined);
		} catch {
			resolve(undefined);
		}
	});
	return database;
}

function done(transaction: IDBTransaction): Promise<void> {
	return new Promise((resolve, reject) => {
		transaction.oncomplete = () => resolve();
		transaction.onerror = () => reject(transaction.error);
		transaction.onabort = () => reject(transaction.error);
	});
}

function result<T>(request: IDBRequest<T>): Promise<T> {
	return new Promise((resolve, reject) => {
		request.onsuccess = () => resolve(request.result);
		request.onerror = () => reject(request.error);
	});
}

/** Exécute `work` dans une transaction ; toute erreur d'IndexedDB rend `fallback` (cache = confort). */
async function withStores<T>(
	mode: IDBTransactionMode,
	fallback: T,
	work: (entries: IDBObjectStore, binaries: IDBObjectStore) => Promise<T> | T
): Promise<T> {
	const db = await openDatabase();
	if (!db) return fallback;
	try {
		const transaction = db.transaction([ENTRIES, BINARIES], mode);
		const finished = done(transaction);
		// `work` peut échouer avant que `finished` ne soit attendu : pas de rejet non géré.
		finished.catch(() => undefined);
		const value = await work(transaction.objectStore(ENTRIES), transaction.objectStore(BINARIES));
		await finished;
		return value;
	} catch {
		return fallback;
	}
}

function info(entry: StoredEntry): CacheEntryInfo {
	const { key, instance, account, url, storedAt, size, contentType, kind } = entry;
	return { key, instance, account, url, storedAt, size, contentType, kind };
}

/** Lit une entrée. Une entrée de plus de 7 jours est ignorée (elle sera supprimée par `expireEntries`). */
export async function readEntry(
	partition: CachePartition,
	url: string,
	now: number = Date.now()
): Promise<CachedResponse | undefined> {
	const key = cacheKey(partition, url);
	return withStores('readonly', undefined, async (entries, binaries) => {
		const entry = (await result(entries.get(key))) as StoredEntry | undefined;
		if (!entry || now - entry.storedAt > MAX_AGE_MS) return undefined;
		if (entry.kind === 'json') {
			return { storedAt: entry.storedAt, contentType: entry.contentType, body: entry.body ?? '' };
		}
		const binary = (await result(binaries.get(key))) as StoredBinary | undefined;
		if (!binary) return undefined;
		return {
			storedAt: entry.storedAt,
			contentType: entry.contentType,
			body: new Blob([binary.bytes], { type: entry.contentType })
		};
	});
}

/**
 * Crée ou remplace une entrée horodatée, puis applique le plafond global en supprimant les entrées
 * les plus anciennes. Rend faux si rien n'a été écrit (trop gros, IndexedDB indisponible).
 */
export async function writeEntry(
	partition: CachePartition,
	url: string,
	response: { contentType: string; body: string | Blob },
	now: number = Date.now(),
	/** Relu dans la transaction : faux si le compte a changé, donc si sa partition a été purgée. */
	stillValid: () => boolean = () => true
): Promise<boolean> {
	const key = cacheKey(partition, url);
	const isText = typeof response.body === 'string';
	// La lecture du Blob précède la transaction : une transaction IndexedDB ne survit pas à une attente.
	const bytes = isText ? undefined : await (response.body as Blob).arrayBuffer();
	const size = isText
		? new TextEncoder().encode(response.body as string).byteLength
		: (bytes as ArrayBuffer).byteLength;
	if (size > MAX_ENTRY_BYTES) {
		await deleteEntry(partition, url);
		return false;
	}

	const entry: StoredEntry = {
		key,
		instance: partition.instance,
		account: partition.account,
		url: normalizeCacheUrl(url),
		storedAt: now,
		size,
		contentType: response.contentType,
		kind: isText ? 'json' : 'binary',
		...(isText ? { body: response.body as string } : {})
	};

	const written = await withStores('readwrite', false, (entries, binaries) => {
		if (!stillValid()) return false;
		entries.put(entry);
		if (bytes) binaries.put({ key, bytes } satisfies StoredBinary);
		else binaries.delete(key);
		return true;
	});
	if (written) await enforceCap();
	return written;
}

export async function deleteEntry(partition: CachePartition, url: string): Promise<void> {
	const key = cacheKey(partition, url);
	await withStores('readwrite', undefined, (entries, binaries) => {
		entries.delete(key);
		binaries.delete(key);
	});
}

async function deleteWhere(keep: (entry: StoredEntry) => boolean): Promise<number> {
	return withStores('readwrite', 0, async (entries, binaries) => {
		const all = (await result(entries.getAll())) as StoredEntry[];
		let removed = 0;
		for (const entry of all) {
			if (keep(entry)) continue;
			entries.delete(entry.key);
			binaries.delete(entry.key);
			removed += 1;
		}
		return removed;
	});
}

/** Supprime toutes les entrées d'une partition. */
export function purgePartition(partition: CachePartition): Promise<number> {
	return deleteWhere(
		(entry) => entry.instance !== partition.instance || entry.account !== partition.account
	);
}

/**
 * Supprime toutes les partitions de compte (d'une instance, ou de toutes) ; la partition `anonyme`
 * (données publiques) est conservée (FS HL-07).
 */
export function purgeAccountPartitions(instance?: string): Promise<number> {
	return deleteWhere(
		(entry) =>
			entry.account === ANONYMOUS || (instance !== undefined && entry.instance !== instance)
	);
}

/** Application : ne garde que les partitions des instances enregistrées (retrait d'une instance). */
export function keepInstances(origins: readonly string[]): Promise<number> {
	return deleteWhere((entry) => origins.includes(entry.instance));
}

/** Supprime les entrées non rafraîchies depuis plus de 7 jours (au démarrage, FS HL-02). */
export function expireEntries(
	now: number = Date.now(),
	maxAge: number = MAX_AGE_MS
): Promise<number> {
	return deleteWhere((entry) => now - entry.storedAt <= maxAge);
}

/** Supprime les entrées les plus anciennes jusqu'à repasser sous le plafond (30 Mo, images comprises). */
export async function enforceCap(maxBytes: number = MAX_CACHE_BYTES): Promise<number> {
	return withStores('readwrite', 0, async (entries, binaries) => {
		const all = (await result(entries.getAll())) as StoredEntry[];
		let total = all.reduce((sum, entry) => sum + entry.size, 0);
		if (total <= maxBytes) return 0;
		let removed = 0;
		for (const entry of all.sort((a, b) => a.storedAt - b.storedAt)) {
			if (total <= maxBytes) break;
			entries.delete(entry.key);
			binaries.delete(entry.key);
			total -= entry.size;
			removed += 1;
		}
		return removed;
	});
}

/** Inventaire du cache, sans les corps (tests, diagnostic, plafond du préchargement). */
export function listEntries(): Promise<CacheEntryInfo[]> {
	return withStores('readonly', [], async (entries) =>
		((await result(entries.getAll())) as StoredEntry[]).map(info)
	);
}

export async function cacheSize(): Promise<number> {
	return (await listEntries()).reduce((sum, entry) => sum + entry.size, 0);
}

/** Vide tout le cache (tests, changement d'instance). */
export async function clearCache(): Promise<void> {
	await withStores('readwrite', undefined, (entries, binaries) => {
		entries.clear();
		binaries.clear();
	});
}
