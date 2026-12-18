/**
 * Parcours complet de l'application sur l'émulateur, contre le vrai backend et ses données
 * d'exemple : instance (FS MOB-02 à MOB-04), session (CPT-02, SEC-11), hors ligne (HL-01 à HL-05,
 * coupure réelle du Wi-Fi et des données mobiles), démarrage à froid, bouton Retour, fichiers.
 *
 * Les étapes se suivent sur le même appareil : la première qui échoue arrête la série.
 */
import { expect, test, type Page } from '@playwright/test';
import { BackendClient } from '../fixtures/backend.ts';
import { App, INSTANCE_HOST, INSTANCE_URL, SECOND_HOST, SECOND_URL, shell } from './device.ts';

/** Comptes publics des données d'exemple (`backend/src/DataFixtures/DemoAccounts.php`). */
const EMAIL = 'evenement@demo.invalid';
const PASSWORD = 'demonstration';
const EVENT = 'Festival des mondes imaginaires';

test.describe.configure({ mode: 'serial' });

let app: App;
let page: Page;

const title = () => page.getByTestId('page-title');
const banner = () => page.getByTestId('offline-banner');
const url = () => page.getByRole('textbox', { name: 'Adresse de l’instance' });

/** Navigation par l'adresse interne de l'application (page neuve, comme un lien profond du menu). */
const open = (path: string) => page.goto(`http://tauri.localhost${path}`);

async function openMenu(): Promise<void> {
	const trigger = page.getByRole('button', { name: 'Menu', exact: true });
	if ((await trigger.getAttribute('aria-expanded')) !== 'true') await trigger.click();
}

async function login(password = PASSWORD): Promise<void> {
	await page.getByRole('textbox', { name: 'Adresse e-mail' }).fill(EMAIL);
	await page.locator('input[name="password"]').fill(password);
	await page.getByTestId('form-submit').click();
}

/** Tout ce que le JavaScript de la page peut lire : stockages, cookies, IndexedDB. */
async function readableByScript(): Promise<string> {
	return page.evaluate(async () => {
		const parts = [
			JSON.stringify({ ...localStorage }),
			JSON.stringify({ ...sessionStorage }),
			document.cookie
		];
		for (const { name } of await indexedDB.databases()) {
			if (!name) continue;
			const database = await new Promise<IDBDatabase>((resolve, reject) => {
				const request = indexedDB.open(name);
				request.onsuccess = () => resolve(request.result);
				request.onerror = () => reject(request.error);
			});
			for (const store of database.objectStoreNames) {
				const rows = await new Promise<unknown[]>((resolve, reject) => {
					const request = database.transaction(store).objectStore(store).getAll();
					request.onsuccess = () => resolve(request.result);
					request.onerror = () => reject(request.error);
				});
				parts.push(JSON.stringify(rows));
			}
			database.close();
		}
		return parts.join('\n');
	});
}

/** Sessions ouvertes du compte, vues par l'instance (la sienne propre comprise). */
async function openSessions(client: BackendClient): Promise<number> {
	const data = (await client.expect(200, 'GET', '/api/me/auth-sessions')) as { member: unknown[] };
	return data.member.length;
}

test.beforeAll(async () => {
	app = await App.connect();
	await app.goOnline();
	await app.install(process.env.APK ?? '');
	page = await app.start();
});

// eslint-disable-next-line no-empty-pattern -- Playwright exige un objet déstructuré ici
test.afterEach(async ({}, info) => {
	if (info.status !== info.expectedStatus) {
		await app.screenshot(info.outputPath('ecran.png')).catch(() => undefined);
		await app.goOnline().catch(() => undefined);
	}
});

test.afterAll(async () => {
	await app?.goOnline();
	await app?.stop();
	await app?.close();
});

test('premier lancement : seul le choix d’une instance est proposé', async () => {
	await expect(page).toHaveURL(/\/instances$/);
	if (!page.url().includes('/fr/'))
		await page.getByRole('link', { name: /français|french/i }).click();
	await expect(title()).toHaveText('Bienvenue dans Conventionist');

	await open('/fr/account');
	await expect(page).toHaveURL(/\/fr\/instances$/);
});

test('une adresse refusée dit pourquoi', async () => {
	const refused = async (address: string, message: RegExp) => {
		await url().fill(address);
		await page.getByTestId('instance-check').click();
		await expect(page.getByText(message)).toBeVisible();
		await expect(url()).toBeFocused();
	};
	await refused('http://asso.example', /n’est pas sécurisée/);
	await refused('pas une adresse', /n’est pas valide/);
	await refused(`${INSTANCE_URL}/ailleurs`, /pas d’instance Conventionist/);
	await refused('http://127.0.0.1:1', /Aucune réponse/);
});

test('l’instance trouvée est montrée avec son hôte, puis ouverte', async () => {
	await url().fill(INSTANCE_URL);
	await page.getByTestId('instance-check').click();
	await expect(page.getByTestId('instance-found')).toContainText(INSTANCE_HOST);
	await page.getByTestId('instance-use').click();

	await expect(page).toHaveURL(/\/fr$/);
	await expect(page.getByTestId('upcoming-events')).toContainText(EVENT);
});

test('lecture publique : évènement, programme, plan', async () => {
	await page.getByRole('link', { name: EVENT, exact: true }).first().click();
	await expect(title()).toHaveText(EVENT);
	const nav = page.getByTestId('event-nav');
	await nav.getByRole('link', { name: 'Programme' }).click();
	await expect(page.getByTestId('session-item').first()).toBeVisible();
	await nav.getByRole('link', { name: /Plan/ }).click();
	await expect(title()).toContainText(/Plan/);
	// L'image du plan passe par la commande native, puis par un Blob.
	await expect
		.poll(() =>
			page.evaluate(() =>
				[...document.querySelectorAll('img, image')].some((element) =>
					(element.getAttribute('src') ?? element.getAttribute('href') ?? '').startsWith('blob:')
				)
			)
		)
		.toBe(true);
});

test('bouton Retour : page précédente, puis menu et fenêtre refermés d’abord', async () => {
	await app.back();
	await expect(page).toHaveURL(/\/schedule/);

	await openMenu();
	await app.back();
	await expect(page.getByRole('button', { name: 'Menu', exact: true })).toHaveAttribute(
		'aria-expanded',
		'false'
	);
	await expect(page).toHaveURL(/\/schedule/);
});

test('connexion : hôte affiché, échec expliqué, puis session ouverte sans jeton lisible', async () => {
	await page.getByTestId('login-link').click();
	await expect(page.getByTestId('instance-host')).toHaveText(INSTANCE_HOST);

	await login('mauvais mot de passe');
	await expect(page.getByTestId('login-failed')).toBeVisible();
	await login();
	await expect(page.getByTestId('logout')).toBeVisible();

	const { list, text } = await app.privateFiles();
	expect(list).toContain('instances.json');
	// Le coffre est chiffré par l'Android Keystore ; le repli en clair n'existe pas.
	expect(list).not.toContain('session-tokens.json');
	expect(list).toContain('shared_prefs');
	expect(text).not.toMatch(/"token"/);
	const readable = await readableByScript();
	expect(readable).toContain('/api/');
	expect(readable).not.toMatch(/"token"|bearer/i);
});

test('lecture connectée : « Mon espace », compte, organisation', async () => {
	await open('/fr/account');
	await expect(title()).toBeVisible();
	await open('/fr/account/settings');
	await expect(page.getByTestId('form-submit').first()).toBeEnabled();
	await open('/fr/manage/events');
	// Toute la tuile est le lien : son nom comprend les dates et le lieu.
	await page.getByRole('main').getByRole('link').filter({ hasText: EVENT }).first().click();
	await expect(page).toHaveURL(/\/manage\/events\/[^/]+/);
	await expect(page.getByTestId('manage-layout')).toContainText(EVENT);
});

test('un export s’ouvre dans la feuille de partage d’Android', async () => {
	const event = /\/manage\/events\/([^/?]+)/.exec(page.url())?.[1] ?? '';
	await open(`/fr/manage/events/${event}/registrations`);
	await page
		.getByRole('button', { name: /CSV|Exporter/ })
		.first()
		.click();
	const dialog = page.getByTestId('file-handoff');
	await expect(dialog).toContainText('.csv');
	await dialog.getByRole('button', { name: 'Partager' }).click();
	await expect.poll(() => app.foreground()).toMatch(/chooser|resolver|intentresolver/i);
	// Un appui envoyé pendant l'animation d'ouverture est ignoré par Android : recommencer.
	await expect(async () => {
		const foreground = await app.foreground();
		if (/chooser|resolver/i.test(foreground)) await app.back();
		expect(foreground).toContain('com.orbitale.conventionist');
	}).toPass({ intervals: [1000], timeout: 20_000 });
});

test('coupure du réseau : bandeau, lecture du cache, écriture interdite', async () => {
	await open('/fr/account/settings');
	await expect(page.getByTestId('form-submit').first()).toBeEnabled();
	await app.goOffline();
	await expect(banner()).toContainText('n’est pas connecté');
	await expect(page.getByTestId('form-submit').first()).toBeDisabled();
	await expect(page.getByTestId('form-offline-help').first()).toBeVisible();

	await open('/fr');
	await expect(page.getByTestId('upcoming-events')).toContainText(EVENT);
	await expect(page.getByTestId('offline-data-date')).toContainText('Données enregistrées le');
});

test('démarrage à froid sans réseau : session et données retrouvées, toujours en lecture seule', async () => {
	await app.stop();
	page = await app.start();
	await expect(page).toHaveURL(/\/fr$/);
	await expect(banner()).toContainText('n’est pas connecté');
	await expect(page.getByTestId('upcoming-events')).toContainText(EVENT);
	await expect(page.getByTestId('logout')).toBeVisible();

	await open('/fr/account/settings');
	await expect(page.getByRole('textbox', { name: /Nom affiché/ })).toHaveValue(/Gwen/);
	await expect(page.getByTestId('form-submit').first()).toBeDisabled();
});

test('retour en ligne : bandeau retiré, écriture de nouveau possible', async () => {
	await app.goOnline();
	await expect(banner()).toHaveAttribute('data-online', 'true', { timeout: 60_000 });
	const name = page.getByRole('textbox', { name: /Nom affiché/ });
	const submit = page.getByTestId('form-submit').first();
	await expect(submit).toBeEnabled();
	await name.fill('Gwen depuis l’application');
	await submit.click();
	await expect(page.getByTestId('notifications')).not.toBeEmpty();

	const client = new BackendClient();
	await client.expect(200, 'POST', '/api/auth/login', { email: EMAIL, password: PASSWORD });
	expect(await client.expect(200, 'GET', '/api/me')).toMatchObject({
		displayName: 'Gwen depuis l’application'
	});
});

test('seconde instance : session et cache séparés, retour à la première sans se reconnecter', async () => {
	await open('/fr/instances');
	await url().fill(SECOND_URL);
	await page.getByTestId('instance-check').click();
	await expect(page.getByTestId('instance-found')).toContainText(SECOND_HOST);
	await page.getByTestId('instance-use').click();
	await expect(page.getByTestId('login-link')).toBeVisible();
	await expect(page.getByTestId('logout')).toHaveCount(0);

	await openMenu();
	await page.getByRole('link', { name: 'Changer d’instance' }).first().click();
	const card = (host: string) => page.getByTestId('instance-card').filter({ hasText: host });
	await card(INSTANCE_HOST).getByTestId('instance-open').click();
	await expect(page.getByTestId('logout')).toBeVisible();

	await open('/fr/instances');
	await card(SECOND_HOST).getByTestId('instance-remove').click();
	await page.getByRole('dialog').getByRole('button', { name: 'Retirer' }).click();
	await expect(card(SECOND_HOST)).toHaveCount(0);
	expect(await readableByScript()).not.toContain(SECOND_HOST);
});

test('déconnexion hors ligne : cache du compte effacé, session révoquée au retour du réseau', async () => {
	const client = new BackendClient();
	await client.expect(200, 'POST', '/api/auth/login', { email: EMAIL, password: PASSWORD });
	const before = await openSessions(client);

	await open('/fr');
	await expect(page.getByTestId('logout')).toBeVisible();
	await app.goOffline();
	await expect(banner()).toContainText('n’est pas connecté');
	await page.getByTestId('logout').click();
	await expect(page.getByTestId('logout')).toHaveCount(0);
	expect(await readableByScript()).not.toContain('"/api/me"');

	await app.stop();
	page = await app.start();
	await expect(page.getByTestId('logout')).toHaveCount(0);

	await app.goOnline();
	await expect(banner()).toHaveAttribute('data-online', 'true', { timeout: 60_000 });
	await expect.poll(() => openSessions(client), { timeout: 60_000 }).toBe(before - 1);
});

test('un lien externe s’ouvre hors de l’application', async () => {
	await open('/fr');
	// L'instance de test est en `http`, que l'application refuse d'ouvrir : lien `https` quelconque.
	await page.evaluate(() => {
		const link = document.createElement('a');
		link.href = 'https://asso.example/';
		document.body.append(link);
		link.click();
	});
	await expect.poll(() => app.foreground()).not.toContain('com.orbitale.conventionist');
	await shell('am start -n com.orbitale.conventionist/.MainActivity');
	await expect(page).toHaveURL(/tauri\.localhost\/fr/);
});

test('le bouton Retour quitte l’application depuis la première page', async () => {
	await app.stop();
	page = await app.start();
	await expect(page).toHaveURL(/\/fr$/);
	await expect(page.getByTestId('upcoming-events')).toBeVisible();
	await app.back();
	await expect.poll(() => app.foreground()).not.toContain('com.orbitale.conventionist');
});
