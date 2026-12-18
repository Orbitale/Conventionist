/**
 * Préchargement pour le hors ligne (FS HL-05, ARCHITECTURE §4.4).
 *
 * Chaque chantier déclare une ou plusieurs LISTES FERMÉES de lectures dans
 * `src/lib/<domaine>/preload.ts` (`export default [ … ] satisfies PreloadList[]`), agrégées ici
 * par glob. Une liste nomme les `operationId` qu'elle a le droit d'émettre ; tout appel planifié
 * hors de cette liste est refusé. Le préchargement ne fait que des lectures par le client
 * généré : c'est la couche réseau qui remplit le cache (et qui applique HL-07 / HL-08).
 *
 * Plafonds : 300 requêtes ou 30 Mo par exécution, images comprises. La fin est signalée par
 * `data-preload="done"` sur `<html>` (posé par la mise en page racine à partir de `preload.status`).
 */
import { isOnline } from './network.svelte.ts';

export const PRELOAD_MAX_REQUESTS = 300;
export const PRELOAD_MAX_BYTES = 30 * 1024 * 1024;
const CONCURRENCY = 4;

export type PreloadCall = {
	/** `operationId` de la lecture (nom de la fonction du client généré). */
	operationId: string;
	/** Émet la lecture et rend la réponse du client généré (ou sa donnée). */
	run: () => Promise<unknown>;
};

export type PreloadAudience = 'visitor' | 'account' | 'manager';

export type PreloadList<TParams = void> = {
	/** Nom de la liste, par exemple `public-event`. */
	id: string;
	/**
	 * `visitor` : lancée par une page (`runPreload('public-event', { slug })`) ;
	 * `account` : lancée après connexion et à chaque retour du réseau (HL-05 b) ;
	 * `manager` : idem, pour les comptes ayant le droit `manage` (HL-05 c).
	 */
	audience: PreloadAudience;
	/** Liste FERMÉE des `operationId` que cette liste peut émettre. */
	operations: readonly string[];
	/**
	 * Planifie les lectures. `fetchNow` émet une lecture tout de suite (comptée dans les plafonds)
	 * et rend sa donnée : il sert à lire d'abord une liste (mes évènements) pour planifier la suite.
	 */
	plan: (
		params: TParams,
		fetchNow: <T>(call: { operationId: string; run: () => Promise<T> }) => Promise<T>
	) => Promise<PreloadCall[]> | PreloadCall[];
};

export type PreloadStatus = 'idle' | 'running' | 'done';
export type PreloadReport = { requests: number; bytes: number; skipped: number; failed: number };

const fragments = import.meta.glob<PreloadList<never>[]>('../*/preload.ts', {
	eager: true,
	import: 'default'
});
// eslint-disable-next-line svelte/prefer-svelte-reactivity -- registre interne, jamais lu par l'interface
const lists = new Map<string, PreloadList<never>>();
for (const fragment of Object.values(fragments)) {
	for (const list of fragment ?? []) lists.set(list.id, list);
}

/** Ajoute une liste hors glob (tests, page de démonstration). */
export function registerPreloadList<TParams>(list: PreloadList<TParams>): void {
	lists.set(list.id, list as unknown as PreloadList<never>);
}

export function preloadLists(audience?: PreloadAudience): PreloadList<never>[] {
	return [...lists.values()].filter((list) => !audience || list.audience === audience);
}

const state = $state<{ status: PreloadStatus; running: number; last: PreloadReport | null }>({
	status: 'idle',
	running: 0,
	last: null
});

export const preload = {
	/** `done` dès qu'au moins un préchargement s'est terminé et qu'aucun n'est en cours. */
	get status(): PreloadStatus {
		return state.status;
	},
	get last(): PreloadReport | null {
		return state.last;
	}
};

function sizeOf(value: unknown): number {
	const data =
		typeof value === 'object' && value !== null && 'data' in value
			? (value as { data: unknown }).data
			: value;
	if (data instanceof Blob) return data.size;
	if (data === undefined) return 0;
	try {
		return JSON.stringify(data).length;
	} catch {
		return 0;
	}
}

/** Exécute des lectures sous plafonds. Les échecs sont comptés, jamais levés. */
export async function runPreloadCalls(
	list: Pick<PreloadList<never>, 'operations'>,
	plan: (
		fetchNow: <T>(call: { operationId: string; run: () => Promise<T> }) => Promise<T>
	) => Promise<PreloadCall[]> | PreloadCall[],
	limits: { maxRequests?: number; maxBytes?: number } = {}
): Promise<PreloadReport> {
	const maxRequests = limits.maxRequests ?? PRELOAD_MAX_REQUESTS;
	const maxBytes = limits.maxBytes ?? PRELOAD_MAX_BYTES;
	// eslint-disable-next-line svelte/prefer-svelte-reactivity -- registre interne, jamais lu par l'interface
	const allowed = new Set(list.operations);
	const report: PreloadReport = { requests: 0, bytes: 0, skipped: 0, failed: 0 };

	const withinLimits = () => isOnline() && report.requests < maxRequests && report.bytes < maxBytes;

	async function execute<T>(call: { operationId: string; run: () => Promise<T> }): Promise<T> {
		if (!allowed.has(call.operationId)) {
			report.skipped += 1;
			throw new Error(`Lecture hors liste de préchargement : ${call.operationId}`);
		}
		if (!withinLimits()) {
			report.skipped += 1;
			throw new Error('Plafond de préchargement atteint');
		}
		report.requests += 1;
		try {
			const value = await call.run();
			report.bytes += sizeOf(value);
			return value;
		} catch (error) {
			report.failed += 1;
			throw error;
		}
	}

	let calls: PreloadCall[];
	try {
		calls = await plan(execute);
	} catch {
		return report;
	}

	const queue = [...calls];
	const worker = async () => {
		for (let call = queue.shift(); call; call = queue.shift()) {
			await execute(call).catch(() => undefined);
		}
	};
	await Promise.all(Array.from({ length: CONCURRENCY }, worker));
	return report;
}

async function track(work: () => Promise<PreloadReport>): Promise<PreloadReport> {
	state.running += 1;
	state.status = 'running';
	try {
		const report = await work();
		state.last = report;
		return report;
	} finally {
		state.running -= 1;
		if (state.running === 0) state.status = 'done';
	}
}

/** Lance une liste par son nom (page d'un évènement : `runPreload('public-event', { slug })`). */
export function runPreload<TParams>(id: string, params: TParams): Promise<PreloadReport> {
	const list = lists.get(id) as PreloadList<TParams> | undefined;
	if (!list) return Promise.resolve({ requests: 0, bytes: 0, skipped: 0, failed: 0 });
	return track(() =>
		runPreloadCalls(list as unknown as PreloadList<never>, (fetchNow) =>
			list.plan(params, fetchNow)
		)
	);
}

/** Lance toutes les listes d'une audience (après connexion, à chaque retour du réseau). */
export function runAudiencePreloads(audiences: PreloadAudience[]): Promise<PreloadReport> {
	const selected = [...lists.values()].filter((list) => audiences.includes(list.audience));
	return track(async () => {
		const total: PreloadReport = { requests: 0, bytes: 0, skipped: 0, failed: 0 };
		for (const list of selected) {
			// Les plafonds valent pour l'ensemble de l'exécution, pas par liste.
			const report = await runPreloadCalls(
				list,
				(fetchNow) => (list as PreloadList<void>).plan(undefined, fetchNow),
				{
					maxRequests: PRELOAD_MAX_REQUESTS - total.requests,
					maxBytes: PRELOAD_MAX_BYTES - total.bytes
				}
			);
			total.requests += report.requests;
			total.bytes += report.bytes;
			total.skipped += report.skipped;
			total.failed += report.failed;
		}
		return total;
	});
}

/** Tests uniquement. */
export function resetPreloadForTests(): void {
	state.status = 'idle';
	state.running = 0;
	state.last = null;
}
