/**
 * Simulations MSW sans service worker : les gestionnaires (ceux générés par orval dans
 * `generated/**\/*.msw.ts`, et ceux de `simulation.ts`) sont résolus par `getResponse()` derrière
 * un transport injecté dans la couche réseau. Rien n'est intercepté au niveau du navigateur :
 * tout le reste de la couche (cache, erreurs, état hors ligne) s'exécute réellement.
 *
 *     const sim = createApiSimulation({ role: 'eventManager' });
 *     setTransport(mswTransport([...simulationHandlers(sim), ...getInstanceMock()]));
 *
 * Réservé aux tests et au développement : ce module (et `msw`) ne doit jamais être importé par
 * une page.
 */
import { getResponse, http as mswHttp, HttpResponse, type RequestHandler } from 'msw';
import type { ApiSimulation, SimulatedResponse } from './simulation.ts';
import type { Transport } from './transport.ts';

function toResponse(simulated: SimulatedResponse): Response {
	const headers = new Headers(simulated.headers);
	if (simulated.bytes)
		return new HttpResponse(simulated.bytes.slice().buffer, { status: simulated.status, headers });
	if (simulated.body === undefined)
		return new HttpResponse(null, { status: simulated.status, headers });
	return new HttpResponse(JSON.stringify(simulated.body), { status: simulated.status, headers });
}

/** Gestionnaires MSW d'une simulation ; les requêtes qu'elle ne connaît pas passent aux suivants. */
export function simulationHandlers(simulation: ApiSimulation): RequestHandler[] {
	return [
		mswHttp.all('*/api/*', async ({ request }) => {
			const url = new URL(request.url);
			let body: unknown;
			if (request.method !== 'GET' && request.method !== 'HEAD') {
				const text = await request.clone().text();
				try {
					body = text === '' ? undefined : JSON.parse(text);
				} catch {
					body = undefined;
				}
			}
			const simulated = simulation.handle({
				method: request.method,
				path: url.pathname,
				query: url.searchParams,
				body
			});
			return simulated ? toResponse(simulated) : undefined;
		})
	];
}

export type MswTransport = Transport & {
	/** Requêtes passées par le transport (méthode et URL), pour vérifier le trafic. */
	readonly calls: Array<{ method: string; url: string }>;
	/** Simule une panne de réseau : toute requête échoue sans réponse. */
	offline: boolean;
};

/** Transport résolvant les requêtes par des gestionnaires MSW ; 404 si aucun ne répond. */
export function mswTransport(
	handlers: RequestHandler[],
	client: 'web' | 'app' = 'web'
): MswTransport {
	const calls: MswTransport['calls'] = [];
	return {
		client,
		calls,
		offline: false,
		async request(url, init) {
			const method = (init.method ?? 'GET').toUpperCase();
			calls.push({ method, url });
			if (this.offline) throw new TypeError('Failed to fetch (simulation hors ligne)');
			if (url === '/instance.json' || url.endsWith('/instance.json')) {
				return new Response(JSON.stringify({ apiBaseUrl: '' }), {
					status: 200,
					headers: { 'content-type': 'application/json' }
				});
			}
			const absolute = new URL(url, 'http://simulation.invalid').href;
			const response = await getResponse(handlers, new Request(absolute, init));
			return (
				response ??
				new Response(JSON.stringify({ status: 404, title: 'Not Found' }), {
					status: 404,
					headers: { 'content-type': 'application/problem+json' }
				})
			);
		}
	};
}
