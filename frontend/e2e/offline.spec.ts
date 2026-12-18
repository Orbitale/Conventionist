import type { Page } from '@playwright/test';
import {
	accountCacheEntries,
	cacheEntries,
	expect,
	MOCK_ACCOUNTS,
	MOCK_PASSWORD,
	readableStorage,
	test,
	waitForServiceWorker
} from './fixtures/index.ts';

/**
 * Hors ligne (FS §4.13, HL-01 à HL-08 ; SEC-11, SEC-15), sur le site construit et servi comme en
 * production. Les données de la vitrine `/manage/_kit` viennent de l'API simulée des fixtures ;
 * `/api/instance` vient du vrai backend.
 */
const KIT = '/fr/manage/_kit';
const MANAGER = MOCK_ACCOUNTS.eventManager;

// Porte automatique hors ligne : Chromium et Firefox, bureau et téléphone (ARCHITECTURE §5.1).
test.skip(
	({ browserName }) => browserName === 'webkit',
	'Hors ligne vérifié sur Chromium et Firefox'
);

const banner = (page: Page) => page.getByTestId('offline-banner');
const firstRow = (page: Page) => page.getByRole('cell', { name: 'Élément 001', exact: true });

/** Se déconnecter par l'interface : bouton direct (site, « Mon espace ») ou menu « Compte » (organisation). */
async function logout(page: Page): Promise<void> {
	const direct = page.getByTestId('logout');
	if (!(await direct.isVisible())) await page.getByRole('button', { name: 'Compte' }).click();
	await page.getByText('Se déconnecter').click();
}

test.describe('lectures', () => {
	test('visiteur : une lecture publique déjà faite reste lisible hors ligne, datée', async ({
		page,
		network
	}) => {
		await page.goto('/fr');
		await expect(page.getByTestId('page-title')).toHaveText('Conventionist');
		await waitForServiceWorker(page);

		await network.goOffline();
		await page.reload();

		// L'interface vient du service worker, la donnée du cache IndexedDB (partition anonyme).
		await expect(page.getByTestId('page-title')).toHaveText('Conventionist');
		await expect(banner(page)).toBeVisible();
		await expect(banner(page)).toContainText('n’est pas connecté');
		await expect(page.getByTestId('offline-data-date')).toContainText('Données enregistrées le');

		const entries = await cacheEntries(page);
		expect(entries.map((entry) => [entry.account, entry.url])).toContainEqual([
			'anonyme',
			'/api/instance'
		]);
	});

	test('espace connecté : page vue → lisible ; page jamais vue → « non disponible hors ligne »', async ({
		page,
		network,
		loginAs
	}) => {
		await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
		await expect(firstRow(page)).toBeVisible();
		await waitForServiceWorker(page);

		await network.goOffline();
		// Rechargement d'une URL profonde hors ligne : page de repli du service worker.
		await page.reload();

		await expect(page.getByTestId('page-title')).toHaveText('Vitrine du socle');
		await expect(firstRow(page)).toBeVisible();
		await expect(page.getByTestId('list-total')).toHaveText('65 résultats');
		await expect(banner(page)).toBeVisible();

		// Page 2 de la liste : jamais lue en ligne.
		await page.goto(`${KIT}?page=2`);
		await expect(page.getByTestId('data-list').getByTestId('offline-unavailable')).toBeVisible();
		await expect(firstRow(page)).toHaveCount(0);
	});

	test('au retour en ligne, la lecture manquante est réémise sans action de l’utilisateur', async ({
		page,
		network,
		loginAs
	}) => {
		await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
		await expect(firstRow(page)).toBeVisible();

		await network.goOffline();
		await expect(banner(page)).toBeVisible({ timeout: 2000 });
		await page.getByRole('button', { name: 'Page suivante' }).click();
		await expect(page.getByTestId('data-list').getByTestId('offline-unavailable')).toBeVisible();

		await network.goOnline();
		await expect(page.getByText('31–60 sur 65')).toBeVisible();
		await expect(page.getByRole('cell', { name: 'Élément 031', exact: true })).toBeVisible();
		await expect(page.getByTestId('offline-unavailable')).toHaveCount(0);

		// Revenir à la première page : elle est relue sur le réseau, pas dans le cache.
		await page.goBack();
		await expect(firstRow(page)).toBeVisible();
	});

	test('une URL profonde jamais visitée se charge hors ligne (page de repli)', async ({
		page,
		network
	}) => {
		await page.goto('/fr');
		await expect(page.getByTestId('page-title')).toHaveText('Conventionist');
		await waitForServiceWorker(page);

		await network.goOffline();
		await page.goto('/en/account/login');

		await expect(page.getByTestId('page-title')).toHaveText('Sign in');
		await expect(page.locator('html')).toHaveAttribute('lang', 'en');
		// Connexion impossible hors ligne : le bouton est désactivé, avec l'explication.
		await expect(page.getByTestId('form-submit')).toBeDisabled();
		await expect(page.getByTestId('form-offline-help')).toBeVisible();
	});

	test('en ligne, sans service worker : le serveur répond par la page de repli', async ({
		browser
	}) => {
		const context = await browser.newContext({ serviceWorkers: 'block' });
		const page = await context.newPage();

		const navigation = await page.goto('/fr/account/login');
		expect(navigation?.status()).toBe(200);
		await expect(page.getByTestId('page-title')).toHaveText('Connexion');

		const reload = await page.reload();
		expect(reload?.status()).toBe(200);
		await expect(page.getByTestId('page-title')).toHaveText('Connexion');

		await context.close();
	});
});

test.describe('bandeau', () => {
	test('apparaît en 2 s au plus hors ligne, disparaît en 5 s au plus au retour', async ({
		page,
		network
	}) => {
		await page.goto('/fr');
		await expect(page.getByTestId('page-title')).toHaveText('Conventionist');
		await expect(banner(page)).toHaveAttribute('role', 'status');
		await expect(banner(page)).toHaveAttribute('data-online', 'true');
		await expect(banner(page)).toBeHidden();

		await network.goOffline();
		await expect(banner(page)).toBeVisible({ timeout: 2000 });
		await expect(banner(page)).toContainText('modifications sont désactivées');

		await network.goOnline();
		await expect(banner(page)).toBeHidden({ timeout: 5000 });
		await expect(banner(page)).toHaveAttribute('data-online', 'true');
	});

	test('sans évènement du navigateur : une requête sans réponse suffit à passer hors ligne', async ({
		page,
		api,
		context,
		loginAs
	}) => {
		await loginAs('eventManager');
		await page.goto(KIT);
		await expect(firstRow(page)).toBeVisible();

		// Le réseau tombe sans que le navigateur le sache (Wi-Fi sans Internet).
		await context.route(
			(url) => url.pathname.startsWith('/api/'),
			(route) => route.abort('connectionfailed')
		);
		await page.getByTestId('sort-capacity').click();

		await expect(banner(page)).toBeVisible({ timeout: 2000 });
		expect(api.offlineWrites()).toEqual([]);
	});
});

test.describe('écritures', () => {
	test('aucune requête modifiante ne quitte l’appareil hors ligne', async ({
		page,
		api,
		network,
		loginAs
	}) => {
		await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
		await expect(firstRow(page)).toBeVisible();

		await network.goOffline();
		await expect(banner(page)).toBeVisible({ timeout: 2000 });

		// Les contrôles d'écriture sont désactivés et reliés à l'explication.
		for (const testid of [
			'kit-write-action',
			'form-submit',
			'kit-delete-kit-001',
			'kit-sensitive'
		]) {
			const control = page.getByTestId(testid).first();
			await expect(control, testid).toBeDisabled();
			await expect(control, testid).toHaveAttribute('aria-describedby', 'offline-write-hint');
		}
		await expect(page.locator('#offline-write-hint')).toContainText('désactivées');
		await expect(page.getByTestId('form-offline-help').first()).toBeVisible();

		// Un contrôle NON gardé tente l'écriture : la couche réseau la refuse avant tout envoi.
		await page.getByTestId('kit-unguarded-write').click();
		await expect(
			page.getByText('cette action sera possible au retour de la connexion').first()
		).toBeVisible();

		// Soumission au clavier du formulaire : rien ne part non plus.
		await page.locator('input[name="name"]').fill('Écrit hors ligne');
		// Entrée ne soumet pas (bouton d'envoi désactivé) ; même forcé par programme, l'envoi ne part pas.
		await page.locator('input[name="name"]').press('Enter');
		await page
			.getByTestId('form')
			.first()
			.evaluate((form: HTMLFormElement) => form.requestSubmit());
		await expect(page.getByTestId('form-error-summary').first()).toContainText('hors ligne');

		expect(api.offlineWrites()).toEqual([]);
		expect(api.simulation.items.some((item) => item.name === 'Écrit hors ligne')).toBe(false);

		// Retour en ligne : la saisie est toujours là, et l'écriture passe.
		await network.goOnline();
		await expect(page.getByTestId('form-submit').first()).toBeEnabled({ timeout: 5000 });
		await expect(page.locator('input[name="name"]')).toHaveValue('Écrit hors ligne');
		await page.getByTestId('form-submit').first().click();
		await expect
			.poll(() => api.simulation.items.some((item) => item.name === 'Écrit hors ligne'))
			.toBe(true);
	});
});

test.describe('confidentialité du cache', () => {
	test('sans « appareil personnel », rien des espaces connectés n’est écrit sur l’appareil', async ({
		page,
		loginAs
	}) => {
		await loginAs('eventManager');
		await page.goto(KIT);
		await expect(firstRow(page)).toBeVisible();
		await expect(page.getByTestId('kit-contacts')).toBeVisible();

		expect(await accountCacheEntries(page)).toEqual([]);
		expect(
			await page.evaluate(() => localStorage.getItem('conventionist:last-account'))
		).toBeNull();
	});

	test('appareil personnel : partition du compte, jamais les réponses marquées « deny », jamais de secret', async ({
		page,
		loginAs
	}) => {
		await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
		await expect(firstRow(page)).toBeVisible();
		await expect(page.getByTestId('kit-contacts')).toBeVisible();
		await expect(page.getByTestId('api-image')).toBeVisible();

		await expect
			.poll(async () => (await accountCacheEntries(page)).map((entry) => entry.url))
			.toContain('/api/_kit/image');
		const entries = await accountCacheEntries(page);
		expect(new Set(entries.map((entry) => entry.account))).toEqual(new Set([MANAGER.id]));
		expect(new Set(entries.map((entry) => entry.instance))).toEqual(
			new Set([new URL(page.url()).origin])
		);
		const urls = entries.map((entry) => entry.url);
		expect(urls.some((url) => url.startsWith('/api/_kit/items'))).toBe(true);
		expect(entries.find((entry) => entry.url === '/api/_kit/image')?.kind).toBe('binary');
		// `X-Offline-Cache: deny` (coordonnées) et authentification : jamais dans un navigateur.
		expect(urls).not.toContain('/api/_kit/contacts');
		expect(urls.filter((url) => url.startsWith('/api/auth') || url === '/api/me')).toEqual([]);

		const storage = await readableStorage(page);
		expect(storage).not.toContain(MOCK_PASSWORD);
		expect(storage).not.toMatch(/bearer|token|PHPSESSID/i);
	});

	test('après déconnexion, la partition du compte est vide', async ({ page, api, loginAs }) => {
		await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
		await expect(firstRow(page)).toBeVisible();
		await expect.poll(async () => (await accountCacheEntries(page)).length).toBeGreaterThan(0);

		await logout(page);

		await expect(page).toHaveURL(/\/fr(\/account\/login.*)?$/);
		expect(await accountCacheEntries(page)).toEqual([]);
		expect(
			await page.evaluate(() => localStorage.getItem('conventionist:last-account'))
		).toBeNull();
		expect(api.requests.filter((request) => request.path === '/api/auth/logout')).toHaveLength(1);
		expect(api.simulation.account).toBeNull();
	});

	test('déconnexion possible hors ligne : purge immédiate, révocation au retour du réseau', async ({
		page,
		api,
		network,
		loginAs
	}) => {
		await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
		await expect(firstRow(page)).toBeVisible();
		await expect.poll(async () => (await accountCacheEntries(page)).length).toBeGreaterThan(0);
		await waitForServiceWorker(page);

		await network.goOffline();
		await expect(banner(page)).toBeVisible({ timeout: 2000 });
		await logout(page);

		await expect.poll(() => accountCacheEntries(page)).toEqual([]);
		expect(
			await page.evaluate(() => localStorage.getItem('conventionist:last-account'))
		).toBeNull();
		expect(api.offlineWrites()).toEqual([]);
		// La session du serveur existe encore : la révocation est différée.
		expect(api.simulation.account).not.toBeNull();

		// Retour du réseau : la révocation différée part, une seule fois.
		await network.goOnline();
		await expect.poll(() => api.simulation.account, { timeout: 10_000 }).toBeNull();
		expect(api.requests.filter((request) => request.path === '/api/auth/logout')).toHaveLength(1);

		// De nouveau hors ligne : l'espace n'est plus consultable sur cet appareil.
		await network.goOffline();
		await page.goto(KIT);
		await expect(page).toHaveURL(/\/fr\/account\/login\?returnTo=/);
		await expect(firstRow(page)).toHaveCount(0);
	});

	test('session révoquée (401) : le cache du compte est purgé', async ({ page, api, loginAs }) => {
		await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
		await expect(firstRow(page)).toBeVisible();
		await expect.poll(async () => (await accountCacheEntries(page)).length).toBeGreaterThan(0);

		// Une lecture du préchargement encore en vol recevrait le 401 avant le clic.
		await expect(page.locator('html')).toHaveAttribute('data-preload', 'done');
		api.simulation.revokeSession();
		await page.getByTestId('sort-capacity').click();

		await expect(page).toHaveURL(/\/fr\/account\/login\?returnTo=/);
		await expect.poll(() => accountCacheEntries(page)).toEqual([]);
	});
});

test.describe('service worker', () => {
	test('ne met jamais `/api/` en cache ; contient la page de repli et les fichiers statiques', async ({
		page
	}) => {
		await page.goto('/fr');
		await expect(page.getByTestId('page-title')).toHaveText('Conventionist');
		await waitForServiceWorker(page);

		const cached = await page.evaluate(async () => {
			const urls: string[] = [];
			for (const name of await caches.keys()) {
				const cache = await caches.open(name);
				urls.push(...(await cache.keys()).map((request) => new URL(request.url).pathname));
			}
			return urls;
		});

		expect(cached).toContain('/200.html');
		expect(cached.some((path) => path.startsWith('/_app/immutable/'))).toBe(true);
		expect(cached.filter((path) => path.startsWith('/api'))).toEqual([]);
	});
});
