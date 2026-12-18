/**
 * Développement du frontend SANS backend (ARCHITECTURE §4.3) : `VITE_API_MOCKS=1 pnpm dev`
 * remplace le transport par les simulations (celles générées par orval + `simulation.ts`).
 * `VITE_API_MOCK_ROLE=eventManager` ouvre d'emblée une session simulée.
 *
 * Sans effet hors du serveur de développement : le code est éliminé de la construction.
 */
import { setTransport } from './transport.ts';

export async function installDevMocks(): Promise<void> {
	if (!import.meta.env.DEV || import.meta.env.VITE_API_MOCKS !== '1') return;

	const [{ mswTransport, simulationHandlers }, { createApiSimulation }] = await Promise.all([
		import('./msw.ts'),
		import('./simulation.ts')
	]);
	const generated = import.meta.glob<Record<string, unknown>>('./generated/endpoints/**/*.msw.ts');
	const handlers = [];
	for (const load of Object.values(generated)) {
		const module = await load();
		for (const [name, value] of Object.entries(module)) {
			// Chaque fichier exporte `get<Tag>Mock()` : la liste de ses gestionnaires.
			if (/^get\w+Mock$/.test(name) && typeof value === 'function' && value.length === 0) {
				handlers.push(...(value as () => import('msw').RequestHandler[])());
			}
		}
	}
	const role = import.meta.env.VITE_API_MOCK_ROLE as
		import('../session/mock-accounts.ts').MockRole | undefined;
	const simulation = createApiSimulation({ role: role ?? null });
	setTransport(mswTransport([...simulationHandlers(simulation), ...handlers]));
	console.info('[conventionist] API simulée (VITE_API_MOCKS=1)');
}
