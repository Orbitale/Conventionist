/**
 * Fixtures Playwright du socle (chantier F0), à réutiliser par tous les chantiers :
 *
 *     import { expect, test } from './fixtures/index.ts';
 *
 *     test('…', async ({ page, api, loginAs, network, a11y }) => {
 *       await loginAs('eventManager');          // session simulée (cookie « déjà posé »)
 *       // ou : const sam = await loginAs('superAdmin', { real: true });   // VRAI compte, vraie session
 *       await page.goto('/fr/manage/…');
 *       await network.goOffline();              // … network.goOnline()
 *       await a11y.check();                     // 0 violation axe, thèmes clair ET sombre
 *     });
 *
 * - `api` : par défaut, les routes de session (`/api/me`, `/api/auth/*`) et de la vitrine
 *   (`/api/_kit/*`) sont SIMULÉES (même simulation que les tests Vitest :
 *   `src/lib/api/simulation.ts`) ; tout le reste de `/api` va au vrai backend de test.
 *   `api.requests` liste chaque requête d'API émise par la page, avec l'état du réseau au moment
 *   de l'émission.
 * - CONNEXION RÉELLE : `loginAs(role, { real: true })` crée un VRAI compte neuf sur le backend de
 *   test (`fixtures/backend.ts`), ouvre une vraie session et rend le compte (adresse, mot de passe,
 *   `totp()`). Dès lors plus rien n'est simulé pour ce test, sauf la vitrine : `/api/me`,
 *   `/api/auth/*` et les droits sont ceux du backend. Rôles : `superAdmin` (second facteur actif),
 *   `admin`, `participant`, `englishSpeaker`. Un rôle contextuel (gestionnaire de lieu ou
 *   d'évènement, responsable d'équipe) s'obtient en créant l'objet par l'API avec un `admin`.
 *   `accounts.create(role)` crée un compte sans connecter la page ; `accounts.session(compte)`
 *   rend un client d'API connecté (préparation de données) ; `api.useRealBackend()` passe au
 *   backend réel sans connexion (visiteur anonyme).
 *   Le site de test est servi en HTTP : le navigateur n'y garde pas un cookie `__Host-` `Secure`,
 *   et son origine n'est pas celle qu'attend le backend de test. En mode réel, la fixture tient
 *   donc le cookie de session à la place du navigateur et émet les requêtes avec l'origine permise.
 * - Firefox : une page CHARGÉE hors ligne (servie par le service worker) échappe ensuite à
 *   l'interception. Dans un test, faire les navigations hors ligne en dernier, ou vérifier le
 *   retour en ligne sans navigation intermédiaire (voir `e2e/offline.spec.ts`).
 */
import AxeBuilder from '@axe-core/playwright';
import { test as base, expect, type BrowserContext, type Page, type Route } from '@playwright/test';
import { createApiSimulation, type ApiSimulation } from '../../src/lib/api/simulation.ts';
import {
	MOCK_ACCOUNTS,
	MOCK_PASSWORD,
	MOCK_TOTP,
	type MockRole
} from '../../src/lib/session/mock-accounts.ts';
import {
	allowedOrigin,
	BackendClient,
	createAccount,
	openSession,
	REAL_PASSWORD,
	SESSION_COOKIE,
	sessionTokenFrom,
	type RealAccount,
	type RealRole
} from './backend.ts';

export {
	BackendClient,
	expect,
	MOCK_ACCOUNTS,
	MOCK_PASSWORD,
	MOCK_TOTP,
	REAL_PASSWORD,
	type MockRole
};
export type { RealAccount, RealRole };

/** Horloge fixe par défaut : samedi 27 mars 2027, 10 h 00 à Paris (veille du passage à l'heure d'été). */
export const FIXED_NOW = '2027-03-27T10:00:00+01:00';

export type RecordedRequest = {
	method: string;
	/** Chemin avec paramètres (`/api/_kit/items?page=2`). */
	path: string;
	/** Vrai si la requête a été émise alors que l'appareil était hors ligne. */
	offline: boolean;
	/** Valeur de l'en-tête `X-Conventionist-Client`. */
	client: string | undefined;
};

export type ApiHarness = {
	simulation: ApiSimulation;
	requests: RecordedRequest[];
	/** Requêtes modifiantes émises hors ligne : doit rester vide (FS HL-04). */
	offlineWrites(): RecordedRequest[];
	clear(): void;
	/** Session réelle tenue par la fixture ; `token` est la valeur du cookie de session. */
	real: { enabled: boolean; token: string | undefined };
	/** Ne simule plus la session : `/api/me` et `/api/auth/*` vont au vrai backend. */
	useRealBackend(): void;
	/** Client d'API partageant la session réelle de la page (même cookie) : préparation, contrôle. */
	client(): BackendClient;
};

export type NetworkControl = {
	goOffline(): Promise<void>;
	goOnline(): Promise<void>;
};

export type CacheEntry = {
	instance: string;
	account: string;
	url: string;
	kind: 'json' | 'binary';
	storedAt: number;
};

export type Theme = 'white' | 'g100';

type LoginOptions = { personalDevice?: boolean; returnTo?: string };

export type LoginAs = {
	/** Connexion RÉELLE : crée un compte neuf sur le backend de test et rend ses identifiants. */
	(role: RealRole, options: LoginOptions & { real: true }): Promise<RealAccount>;
	/** Session simulée. `personalDevice` passe par le formulaire de connexion (FS HL-08). */
	(role: MockRole, options?: LoginOptions & { real?: false }): Promise<void>;
};

const REAL_ROLES: readonly string[] = ['superAdmin', 'admin', 'participant', 'englishSpeaker'];

type Fixtures = {
	api: ApiHarness;
	network: NetworkControl;
	/** À appeler avant `page.goto` (sauf `personalDevice`, qui passe par le formulaire de connexion). */
	loginAs: LoginAs;
	/** Vrais comptes du backend de test, sans connecter la page. */
	accounts: {
		create(role: RealRole, options?: { displayName?: string }): Promise<RealAccount>;
		/** Client d'API connecté en tant que ce compte (préparation de données). */
		session(account: RealAccount): Promise<BackendClient>;
	};
	/** Fige l'horloge de la page (`Date`), les minuteries continuent de tourner. */
	freezeClock: (at?: string | Date) => Promise<void>;
	a11y: {
		/** 0 violation axe (WCAG 2.2 AA) sur la page courante, dans chaque thème demandé. */
		check(options?: { themes?: Theme[]; exclude?: string[] }): Promise<void>;
	};
};

type Installed = { offline: boolean; attach(): Promise<void>; detach(): Promise<void> };

const installed = new WeakMap<BrowserContext, Installed>();

const isApi = (url: URL) => url.pathname.startsWith('/api/');

async function installApi(context: BrowserContext, harness: ApiHarness): Promise<Installed> {
	const state: Installed = {
		offline: false,
		attach: async () => {
			await context.route(isApi, handler);
		},
		detach: () => context.unroute(isApi, handler)
	};
	installed.set(context, state);

	// Toute requête d'API ÉMISE par la page est notée, qu'elle aboutisse ou non.
	context.on('request', (request) => {
		const url = new URL(request.url());
		if (!isApi(url)) return;
		harness.requests.push({
			method: request.method(),
			path: url.pathname + url.search,
			offline: state.offline,
			client: request.headers()['x-conventionist-client']
		});
	});

	async function handler(route: Route): Promise<void> {
		const request = route.request();
		const url = new URL(request.url());
		const method = request.method();

		// Hors ligne : rien ne répond, pas même la simulation.
		if (state.offline) return route.abort('internetdisconnected');

		let body: unknown;
		if (method !== 'GET' && method !== 'HEAD') {
			try {
				body = request.postDataJSON();
			} catch {
				body = undefined;
			}
		}
		// Mode réel : seule la vitrine reste simulée (elle n'existe pas côté serveur).
		const simulated =
			harness.real.enabled && !url.pathname.startsWith('/api/_kit/')
				? undefined
				: harness.simulation.handle({
						method,
						path: url.pathname,
						query: url.searchParams,
						body
					});
		// Route inconnue de la simulation : le vrai backend de test répond.
		if (!simulated) {
			const write = method !== 'GET' && method !== 'HEAD';
			if (!harness.real.enabled && !(write && siteOriginRefused(url))) return route.fallback();
			return forward(route, harness, write);
		}

		return route.fulfill({
			status: simulated.status,
			headers: simulated.headers,
			body: simulated.bytes
				? Buffer.from(simulated.bytes)
				: simulated.body === undefined
					? ''
					: JSON.stringify(simulated.body)
		});
	}

	await state.attach();
	return state;
}

/** L'origine du site de test n'est pas celle que le backend accepte pour une écriture (SEC-13). */
function siteOriginRefused(url: URL): boolean {
	return url.origin !== allowedOrigin();
}

/**
 * Relaie une requête au backend à la place du navigateur : cookie de session tenu par la fixture
 * (le site de test est en HTTP, un cookie `__Host-` `Secure` n'y vit pas) et origine permise.
 */
async function forward(route: Route, harness: ApiHarness, write: boolean): Promise<void> {
	const headers = { ...route.request().headers() };
	delete headers.cookie;
	if (harness.real.token) headers.cookie = `${SESSION_COOKIE}=${harness.real.token}`;
	if (write || headers.origin) headers.origin = allowedOrigin();

	let response;
	try {
		response = await route.fetch({ headers, maxRedirects: 0 });
	} catch {
		// Page ou contexte fermé pendant la requête, ou backend injoignable.
		return route.abort('failed').catch(() => undefined);
	}
	const token = sessionTokenFrom(
		response
			.headersArray()
			.filter((header) => header.name.toLowerCase() === 'set-cookie')
			.map((header) => header.value)
	);
	if (token !== undefined && harness.real.enabled) harness.real.token = token || undefined;
	await route.fulfill({ response }).catch(() => undefined);
}

export const test = base.extend<Fixtures>({
	// WebKit : Playwright n'intercepte pas les requêtes d'une page contrôlée par un service worker ;
	// l'API simulée ne répondrait plus dès sa prise en main. Il y est donc bloqué (le hors ligne est
	// vérifié sur Chromium et Firefox, ARCHITECTURE §5.1).
	serviceWorkers: async ({ browserName }, use) => {
		await use(browserName === 'webkit' ? 'block' : 'allow');
	},

	// `auto` : la simulation est installée même si le test ne demande pas `api`.
	api: [
		async ({ context }, use) => {
			const requests: RecordedRequest[] = [];
			const harness: ApiHarness = {
				simulation: createApiSimulation(),
				requests,
				offlineWrites: () =>
					requests.filter(
						(request) => request.offline && !['GET', 'HEAD'].includes(request.method)
					),
				clear: () => void requests.splice(0),
				real: { enabled: false, token: undefined },
				useRealBackend() {
					harness.real.enabled = true;
				},
				client() {
					const client = new BackendClient();
					client.token = harness.real.token;
					return client;
				}
			};
			await installApi(context, harness);
			await use(harness);
		},
		{ auto: true }
	],

	network: async ({ context, api }, use) => {
		void api;
		const state = installed.get(context);
		if (!state) throw new Error('La fixture `api` doit être installée avant `network`.');
		await use({
			async goOffline() {
				state.offline = true;
				// L'interception des requêtes empêche Firefox de servir une navigation depuis le service
				// worker : hors ligne, on la retire (plus rien ne répond de toute façon).
				// Réseau coupé d'abord : une lecture émise entre les deux irait au vrai serveur.
				await context.setOffline(true);
				await state.detach();
			},
			async goOnline() {
				await state.attach();
				state.offline = false;
				await context.setOffline(false);
			}
		});
		await context.setOffline(false);
	},

	loginAs: async ({ page, api }, use) => {
		async function fillLoginForm(
			credentials: {
				email: string;
				password: string;
				locale: string;
				totp?: () => Promise<string>;
			},
			options: LoginOptions
		): Promise<void> {
			const locale = credentials.locale === 'en' ? 'en' : 'fr';
			const returnTo = options.returnTo ?? `/${locale}/account`;
			await page.goto(`/${locale}/account/login?returnTo=${encodeURIComponent(returnTo)}`);
			await page.locator('input[name="email"]').fill(credentials.email);
			await page.locator('input[name="password"]').fill(credentials.password);
			await page.locator('input[name="personalDevice"]').check({ force: true });
			await page.getByTestId('form-submit').click();
			if (credentials.totp) {
				await page.locator('input[name="totp"]').fill(await credentials.totp());
				await page.getByTestId('form-submit').click();
			}
			await page.waitForURL((url) => url.pathname + url.search === returnTo);
		}

		const loginAs = async (
			role: MockRole,
			options: LoginOptions & { real?: boolean } = {}
		): Promise<RealAccount | void> => {
			if (options.real) {
				if (!REAL_ROLES.includes(role)) {
					throw new Error(
						`Pas de connexion réelle pour « ${role} » : créez l'objet (lieu, évènement, équipe) par l'API avec un compte « admin », ou gardez la session simulée.`
					);
				}
				const account = await createAccount(role as RealRole);
				api.useRealBackend();
				if (options.personalDevice) {
					await fillLoginForm(
						// `account.totp` existe toujours et lève sans second facteur : à écraser.
						{ ...account, totp: account.totpSecret ? () => account.totp() : undefined },
						options
					);
				} else {
					// Équivalent d'un cookie de session déjà posé : à appeler avant `page.goto`.
					api.real.token = (await openSession(account)).token;
				}
				return account;
			}

			if (!options.personalDevice) {
				// Équivalent d'un cookie de session déjà posé : à appeler avant `page.goto`.
				api.simulation.signIn(role);
				return;
			}
			const account = MOCK_ACCOUNTS[role];
			await fillLoginForm(
				{
					email: account.email,
					password: MOCK_PASSWORD,
					locale: account.locale,
					...(account.totpEnabled ? { totp: () => Promise.resolve(MOCK_TOTP) } : {})
				},
				options
			);
		};
		await use(loginAs as LoginAs);
	},

	// eslint-disable-next-line no-empty-pattern -- Playwright exige la déstructuration
	accounts: async ({}, use) => {
		await use({ create: createAccount, session: openSession });
	},

	freezeClock: async ({ page }, use) => {
		await use(async (at = FIXED_NOW) => {
			await page.clock.setFixedTime(new Date(at));
		});
	},

	a11y: async ({ page }, use) => {
		await use({
			async check({ themes = ['white', 'g100'] as Theme[], exclude = [] as string[] } = {}) {
				const initial = await currentTheme(page);
				for (const theme of themes) {
					await setTheme(page, theme);
					let builder = new AxeBuilder({ page }).withTags([
						'wcag2a',
						'wcag2aa',
						'wcag21a',
						'wcag21aa',
						'wcag22aa'
					]);
					for (const selector of exclude) builder = builder.exclude(selector);
					const { violations } = await builder.analyze();
					const summary = violations.map(
						(violation) =>
							`[${theme}] ${violation.id} (${violation.impact}) : ${violation.help}\n` +
							violation.nodes.map((node) => `    ${node.target.join(' ')}`).join('\n')
					);
					expect(summary, `violations axe, thème ${theme}`).toEqual([]);
				}
				// La page est rendue dans son thème de départ (une modale ouverte masque la bascule).
				if (themes.length > 1) await setTheme(page, initial);
			}
		});
	}
});

/** Thème courant (`white` clair, `g100` sombre), lu sur `<html theme>`. */
export async function currentTheme(page: Page): Promise<Theme> {
	return (await page.locator('html').getAttribute('theme')) === 'g100' ? 'g100' : 'white';
}

/** Bascule le thème par le bouton de l'interface, comme un utilisateur. */
export async function setTheme(page: Page, theme: Theme): Promise<void> {
	if ((await currentTheme(page)) === theme) return;
	await page.getByTestId('theme-toggle').first().click();
	await expect(page.locator('html')).toHaveAttribute('theme', theme);
	// Les transitions de couleur de Carbon fausseraient la mesure des contrastes.
	await page.waitForTimeout(250);
}

/** Attend que le service worker contrôle la page (interface disponible hors ligne). */
export async function waitForServiceWorker(page: Page): Promise<void> {
	await page.evaluate(async () => {
		await navigator.serviceWorker.ready;
		if (!navigator.serviceWorker.controller) {
			await new Promise<void>((resolve) =>
				navigator.serviceWorker.addEventListener('controllerchange', () => resolve(), {
					once: true
				})
			);
		}
	});
}

/** Contenu du cache hors ligne (IndexedDB), pour vérifier partitions et purge (FS HL-07). */
export async function cacheEntries(page: Page): Promise<CacheEntry[]> {
	return page.evaluate(async () => {
		const names = (await indexedDB.databases()).map((database) => database.name);
		if (!names.includes('conventionist-offline')) return [];
		const database = await new Promise<IDBDatabase>((resolve, reject) => {
			const request = indexedDB.open('conventionist-offline');
			request.onsuccess = () => resolve(request.result);
			request.onerror = () => reject(request.error);
		});
		try {
			if (!database.objectStoreNames.contains('entries')) return [];
			const rows = await new Promise<Array<Record<string, unknown>>>((resolve, reject) => {
				const request = database.transaction('entries').objectStore('entries').getAll();
				request.onsuccess = () => resolve(request.result);
				request.onerror = () => reject(request.error);
			});
			return rows.map((row) => ({
				instance: String(row.instance),
				account: String(row.account),
				url: String(row.url),
				kind: row.kind === 'binary' ? ('binary' as const) : ('json' as const),
				storedAt: Number(row.storedAt)
			}));
		} finally {
			database.close();
		}
	});
}

/** Entrées du cache appartenant à un compte (tout sauf la partition `anonyme`). */
export async function accountCacheEntries(page: Page): Promise<CacheEntry[]> {
	return (await cacheEntries(page)).filter((entry) => entry.account !== 'anonyme');
}

/** Tout ce que le JavaScript de la page peut lire dans le stockage local (SEC-11, SEC-15). */
export async function readableStorage(page: Page): Promise<string> {
	return page.evaluate(async () => {
		const parts: string[] = [
			JSON.stringify({ ...localStorage }),
			JSON.stringify({ ...sessionStorage })
		];
		parts.push(document.cookie);
		for (const info of await indexedDB.databases()) {
			if (!info.name) continue;
			const database = await new Promise<IDBDatabase>((resolve, reject) => {
				const request = indexedDB.open(info.name as string);
				request.onsuccess = () => resolve(request.result);
				request.onerror = () => reject(request.error);
			});
			for (const store of Array.from(database.objectStoreNames)) {
				const rows = await new Promise<unknown[]>((resolve, reject) => {
					const request = database.transaction(store).objectStore(store).getAll();
					request.onsuccess = () => resolve(request.result);
					request.onerror = () => reject(request.error);
				});
				parts.push(
					JSON.stringify(rows, (_key, value) =>
						value instanceof Blob ? `[Blob ${value.size}]` : value
					)
				);
			}
			database.close();
		}
		return parts.join('\n');
	});
}

/** La page ne défile pas horizontalement (FS P-7). */
export async function expectNoHorizontalScroll(page: Page): Promise<void> {
	// Relu quelques instants : un changement de largeur ne se répercute pas aussitôt partout.
	await expect
		.poll(
			() =>
				page.evaluate(
					() => document.documentElement.scrollWidth - document.documentElement.clientWidth
				),
			{ message: 'défilement horizontal de la page' }
		)
		.toBeLessThanOrEqual(1);
}
