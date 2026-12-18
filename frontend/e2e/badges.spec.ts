/** Badges (FS BADGE-01 à BADGE-06), contre le vrai backend, PDF compris. */
import { readFile } from 'node:fs/promises';
import type { Page } from '@playwright/test';
import {
	createEvent,
	expect,
	modalPrimary,
	test,
	title,
	type SeededEvent
} from './fixtures/events.ts';
import {
	expectNoHorizontalScroll,
	waitForServiceWorker,
	type BackendClient
} from './fixtures/index.ts';

type Ref = { id: string; version: number };
type Type = Ref & { kind: string };

const url = (event: SeededEvent, path = '') => `/fr/manage/events/${event.id}/badges${path}`;
const post = async (client: BackendClient, path: string, body: object, status = 201) =>
	(await client.expect(status, 'POST', path, body)) as Ref;
const addType = (client: BackendClient, event: SeededEvent, name = 'Presse') =>
	post(client, `/api/events/${event.id}/badge-types`, {
		name,
		printedLabel: name.toUpperCase(),
		color: '#f1c21b',
		format: 'card_86x54'
	});
async function addEntries(client: BackendClient, type: Ref, names: string[]) {
	const { status } = await client.call('POST', `/api/badge-types/${type.id}/entries/add`, {
		entries: names.map((name) => ({ name }))
	});
	expect(status).toBeLessThan(300);
}
const entry = (page: Page, name: string) =>
	page.getByRole('row').filter({ has: page.getByText(name, { exact: true }) });

async function downloadPdf(page: Page): Promise<Buffer> {
	const event = page.waitForEvent('download');
	await page.getByTestId('pdf-download').click();
	const download = await event;
	expect(download.suggestedFilename()).toMatch(/\.pdf$/);
	return readFile(await download.path());
}

/** Ouvre une page et attend ses données : le premier appel d'un backend à froid est lent. */
async function visit(page: Page, path: string) {
	// `a11y.check` laisse le pointeur sur le bouton de thème, dont l'infobulle élargit la page.
	await page.mouse.move(260, 400);
	await page.goto(path);
	await expect(title(page)).toBeVisible({ timeout: 20_000 });
	await expect(page.getByRole('main').getByText('Chargement…')).toHaveCount(0, { timeout: 20_000 });
}

test('liste libre : création, noms, aperçu et PDF téléchargé', async ({ page, loginAs, api }) => {
	test.setTimeout(90_000);
	await loginAs('admin', { real: true });
	const event = await createEvent(api.client());
	await visit(page, url(event));
	await expect(page.getByTestId('badge-type')).toHaveCount(2);
	await page.getByRole('button', { name: 'Nouvelle liste' }).click();
	await page.getByRole('button', { name: 'Presse' }).click();
	await expect(page.getByLabel('Mention imprimée')).toHaveValue('PRESSE');
	await page.getByRole('button', { name: 'Créer la liste' }).click();
	await expect(title(page)).toHaveText('Presse');

	await page.getByTestId('entries-add').click();
	await page.getByLabel('Un badge par ligne').fill('Andrea Costa ; La Gazette\nMorgan Lee\n');
	await modalPrimary(page).click();
	await expect(entry(page, 'Andrea Costa')).toContainText('La Gazette');

	await page.getByTestId('pdf-all').click();
	await expect(page.getByTestId('pdf-preview')).toHaveAttribute('data-rendered', 'true', {
		timeout: 30_000
	});
	const pdf = await downloadPdf(page);
	expect(pdf.subarray(0, 4).toString()).toBe('%PDF');
	expect(pdf.length).toBeGreaterThan(1000);
});

test('sélection et badges vierges', async ({ page, loginAs, api }) => {
	test.setTimeout(60_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const type = await addType(client, event);
	await addEntries(client, type, ['Andrea Costa', 'Morgan Lee']);
	await visit(page, url(event, `/${type.id}`));
	await expect(page.getByTestId('pdf-selection')).toBeDisabled();
	await page.getByText('Morgan Lee', { exact: true }).click();
	await expect(page.getByTestId('selection-count')).toHaveText('1 sélectionné');
	await page.getByTestId('pdf-selection').click();
	await expect(page.getByTestId('pdf')).toBeVisible();

	await page.getByLabel('Badges vierges', { exact: true }).fill('501');
	await expect(page.getByTestId('pdf-blank')).toBeDisabled();
	await page.getByLabel('Badges vierges', { exact: true }).fill('12');
	await page.getByTestId('pdf-blank').click();
	await expect(page.getByTestId('pdf-preview')).toContainText('Page 1 sur 2', { timeout: 30_000 });
	expect((await downloadPdf(page)).subarray(0, 4).toString()).toBe('%PDF');
});

test('import CSV : erreurs par ligne, puis fichier corrigé', async ({
	page,
	loginAs,
	api,
	browserName
}) => {
	test.skip(
		browserName === 'webkit',
		'Playwright ne transmet pas le corps des envois de fichier de WebKit au relais des tests'
	);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const type = await addType(client, event);
	await visit(page, url(event, `/${type.id}`));
	await page.getByTestId('entries-import').click();
	const file = (text: string) => ({
		name: 'badges.csv',
		mimeType: 'text/csv',
		buffer: Buffer.from(text)
	});
	const input = page.locator('.bx--modal.is-visible input[type="file"]');
	await input.setInputFiles(file('nom;fonction\nAndrea;Presse\n;sans nom\nMorgan;a;b\n'));
	await modalPrimary(page).click();
	const errors = page.getByTestId('import-errors').getByRole('listitem');
	await expect(errors).toHaveCount(2);
	await expect(errors.nth(0)).toContainText('Ligne 3');
	await expect(errors.nth(1)).toContainText('Ligne 4 : plus de deux colonnes');

	await input.setInputFiles(file('nom;fonction\nAndrea;Presse\nMorgan;Radio\n'));
	await modalPrimary(page).click();
	await expect(entry(page, 'Andrea')).toContainText('Presse');
	await expect(entry(page, 'Morgan')).toContainText('Radio');
});

test('liste des bénévoles : remplie à l’ouverture, à vérifier, à retirer', async ({
	page,
	loginAs,
	api
}) => {
	test.setTimeout(60_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const add = (name: string) => post(client, `/api/events/${event.id}/volunteers`, { name });
	const [alix, sacha] = [await add('Alix Moreau'), await add('Sacha Petit')];
	const types = (await client.expect(200, 'GET', `/api/events/${event.id}/badge-types`)) as {
		member: Type[];
	};
	const type = types.member.find(({ kind }) => kind === 'volunteer');
	await visit(page, url(event, `/${type?.id}`));
	await expect(page.getByTestId('badge-entry')).toHaveCount(2);
	await expect(entry(page, 'Alix Moreau')).toBeVisible();

	// Badges corrigés à la main : ils ne changent plus sans qu'on le dise.
	for (const [name, next] of [
		['Alix Moreau', 'Alix M.'],
		['Sacha Petit', 'Sacha P.']
	] as const) {
		await entry(page, name).getByTestId('entry-edit').click();
		await page.locator('.bx--modal.is-visible').getByLabel('Nom', { exact: true }).fill(next);
		await modalPrimary(page).click();
		await expect(entry(page, next)).toBeVisible();
	}
	await client.expect(200, 'PUT', `/api/volunteers/${alix.id}`, {
		name: 'Alix Durand',
		version: alix.version
	});
	await post(client, `/api/volunteers/${sacha.id}/decline`, { version: sacha.version }, 200);

	await page.reload();
	await expect(entry(page, 'Alix M.')).toContainText('À vérifier');
	await expect(entry(page, 'Sacha P.')).toContainText('À retirer');
	await page.getByTestId('flag-filter').getByRole('button', { name: '1 à retirer' }).click();
	await expect(page.getByTestId('badge-entry')).toHaveCount(1);
	await expect(page.getByTestId('pdf-all')).toHaveText(/PDF du badge/);
});

test('gestionnaire d’un autre évènement : refus', async ({ page, loginAs, accounts, api }) => {
	const owner = await accounts.session(await accounts.create('admin'));
	const event = await createEvent(owner);
	const type = await addType(owner, event, 'Liste secrète');
	await loginAs('admin', { real: true });
	await page.goto(url(event, `/${type.id}`));
	await expect(
		page.getByText('Accès refusé').or(page.getByText('introuvable')).first()
	).toBeVisible({
		timeout: 20_000
	});
	await expect(page.getByText('Liste secrète')).toHaveCount(0);
	const { status } = await api.client().call('POST', `/api/badge-types/${type.id}/pdf`, {});
	expect([403, 404]).toContain(status);
});

test('clavier seul : ajouter un badge', async ({ page, loginAs, api }) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const type = await addType(client, event);
	await visit(page, url(event, `/${type.id}`));
	await page.getByTestId('entries-add').focus();
	await page.keyboard.press('Enter');
	await expect(page.getByLabel('Un badge par ligne')).toBeFocused();
	await page.keyboard.type('Andrea Costa');
	await expect(modalPrimary(page)).toBeEnabled();
	await modalPrimary(page).focus();
	await page.keyboard.press('Enter');
	await expect(entry(page, 'Andrea Costa')).toBeVisible();
});

test('hors ligne : liste lisible, génération désactivée', async ({
	page,
	loginAs,
	api,
	network,
	browserName
}) => {
	test.skip(browserName === 'webkit', 'Hors ligne vérifié sur Chromium et Firefox');
	await loginAs('superAdmin', {
		real: true,
		personalDevice: true,
		returnTo: '/fr/manage/events'
	});
	const client = api.client();
	const event = await createEvent(client);
	const type = await addType(client, event);
	await addEntries(client, type, ['Andrea Costa']);
	await visit(page, url(event, `/${type.id}`));
	await expect(entry(page, 'Andrea Costa')).toBeVisible();
	await waitForServiceWorker(page);
	await network.goOffline();
	await expect(page.getByTestId('pdf-all')).toBeDisabled();
	await page.reload();
	await expect(entry(page, 'Andrea Costa')).toBeVisible();
	await expect(page.getByTestId('entries-add')).toBeDisabled();
	expect(api.offlineWrites()).toEqual([]);
});

test('accessibilité et largeur', async ({ page, loginAs, api, a11y }) => {
	test.setTimeout(120_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const type = await addType(client, event);
	await addEntries(client, type, ['Andrea Costa', 'Maxence Girard-Dupont de la Tour']);
	for (const path of ['', '/new', `/${type.id}`, `/${type.id}/settings`]) {
		await test.step(path || '/', async () => {
			await visit(page, url(event, path));
			await expect(title(page)).toBeVisible();
			await page.waitForLoadState('networkidle');
			await expectNoHorizontalScroll(page);
			await a11y.check();
		});
	}
	await visit(page, url(event, `/${type.id}`));
	await page.getByTestId('pdf-all').click();
	await expect(page.getByTestId('pdf-preview')).toHaveAttribute('data-rendered', 'true', {
		timeout: 30_000
	});
	await expectNoHorizontalScroll(page);
	await a11y.check();
});
