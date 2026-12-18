/**
 * Fixtures du chantier « lieux et plans » : celles du socle, plus une simulation à état des
 * opérations Venue, fichiers et invitations (le backend répond encore 501).
 *
 *   import { expect, test } from './fixtures/venues.ts';
 *   test('…', async ({ page, loginAs, venues }) => { … venues.maps … });
 *
 * La session reste celle du socle (`loginAs`, `api.simulation`) : le compte qui « émet » chaque
 * requête est le compte simulé courant. À retirer quand l'API réelle répond : les tests ne
 * changent pas, seule la préparation des données passe par `accounts` / `api.client()`.
 */
import type { Route } from '@playwright/test';
import {
	createVenueSimulation,
	type SimActor,
	type VenueSimulation
} from '../../src/lib/venues/testing/simulation.ts';
import { findPng, samplePlanPng } from '../../src/lib/venues/testing/png.ts';
import { test as base, type NetworkControl } from './index.ts';

export * from './index.ts';
export { SIM_IDS } from '../../src/lib/venues/testing/simulation.ts';
export { pngSize, samplePlanPng } from '../../src/lib/venues/testing/png.ts';

type VenueFixtures = { venues: VenueSimulation; network: NetworkControl };

type Plug = { offline: boolean; attach(): Promise<void>; detach(): Promise<void> };
const plugs = new WeakMap<object, Plug>();

export const test = base.extend<VenueFixtures>({
	venues: [
		async ({ context, api, browserName }, use) => {
			const simulation = createVenueSimulation();
			const matches = (url: URL) => simulation.matches(url.pathname);

			const actor = (): SimActor | null => {
				const account = api.simulation.account;
				return account
					? {
							id: account.id,
							displayName: account.displayName,
							email: account.email,
							admin: account.canCreateVenue,
							superAdmin: account.superAdmin
						}
					: null;
			};

			const handler = async (route: Route): Promise<void> => {
				const request = route.request();
				const url = new URL(request.url());
				if (plug.offline) return route.abort('internetdisconnected');

				const method = request.method();
				let body: unknown;
				let upload: Uint8Array | undefined;
				if (method !== 'GET' && method !== 'HEAD') {
					const type = request.headers()['content-type'] ?? '';
					if (type.startsWith('multipart/form-data')) {
						const raw = request.postDataBuffer();
						// WebKit ne livre pas à Playwright le corps d'un envoi de fichier : la simulation reçoit
						// alors une image de substitution (le vrai backend, lui, lira le fichier envoyé).
						upload =
							(raw ? findPng(new Uint8Array(raw)) : undefined) ??
							(browserName === 'webkit' ? samplePlanPng(800, 500) : undefined);
					} else {
						try {
							body = request.postDataJSON();
						} catch {
							body = undefined;
						}
					}
				}
				const response = simulation.handle(
					{ method, path: url.pathname, query: url.searchParams, body, upload },
					actor()
				);
				await route.fulfill({
					status: response.status,
					headers: {
						'content-type': 'application/ld+json',
						...(response.headers ?? {})
					},
					body: response.bytes
						? Buffer.from(response.bytes)
						: response.body === undefined
							? ''
							: JSON.stringify(response.body)
				});
			};

			const plug: Plug = {
				offline: false,
				// Posée après celle du socle : Playwright l'interroge donc en premier.
				attach: async () => {
					await context.route(matches, handler);
				},
				detach: () => context.unroute(matches, handler)
			};
			plugs.set(context, plug);

			// Ré-authentification réussie auprès de la simulation du socle (SEC-24) : la nôtre le sait.
			context.on('response', (response) => {
				if (
					new URL(response.url()).pathname === '/api/auth/reauthenticate' &&
					response.status() === 204
				) {
					simulation.markReauthenticated();
				}
			});

			await plug.attach();
			await use(simulation);
		},
		{ auto: true }
	],

	network: async ({ network, context, venues }, use) => {
		void venues;
		const plug = plugs.get(context);
		if (!plug) throw new Error('La fixture `venues` doit être installée avant `network`.');
		await use({
			async goOffline() {
				plug.offline = true;
				await plug.detach();
				await network.goOffline();
			},
			async goOnline() {
				await network.goOnline();
				await plug.attach();
				plug.offline = false;
			}
		});
	}
});
