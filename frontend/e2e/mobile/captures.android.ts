/**
 * Captures des écrans principaux de l'application, en clair et en sombre, à relire à l'œil :
 *
 *     make test-android SPEC=captures CAPTURES_DIR=/chemin
 *
 * Sans `CAPTURES_DIR`, rien n'est joué : ce n'est pas une vérification automatique.
 */
import { expect, test } from '@playwright/test';
import { App, INSTANCE_URL } from './device.ts';

const directory = process.env.CAPTURES_DIR ?? '';
const EVENT = 'Festival des mondes imaginaires';
const SLUG = 'festival-des-mondes-imaginaires';

test.skip(directory === '', 'CAPTURES_DIR non défini');

test('captures', async () => {
	test.setTimeout(600_000);
	const app = await App.connect();
	await app.goOnline();
	await app.install(process.env.APK ?? '');
	const page = await app.start();
	const open = (path: string) => page.goto(`http://tauri.localhost${path}`);
	const setTheme = (theme: string) =>
		page.evaluate((value) => localStorage.setItem('conventionist:theme', value), theme);
	/** La même page dans les deux thèmes, une fois affichée. */
	const shoot = async (
		name: string,
		path: string,
		ready: string,
		prepare?: () => Promise<void>
	) => {
		for (const [theme, label] of [
			['white', 'clair'],
			['g100', 'sombre']
		] as const) {
			await setTheme(theme);
			await open(path);
			await expect(page.locator(ready).first()).toBeVisible();
			await prepare?.();
			await page.waitForTimeout(1500);
			await app.screenshot(`${directory}/${name}-${label}.png`);
		}
	};
	const title = '[data-testid="page-title"]';

	await shoot('01-premier-lancement', '/fr/instances', title);
	await shoot('02-instance-refusee', '/fr/instances', title, async () => {
		await page.locator('#instance-url').click();
		await page.locator('#instance-url').fill('http://asso.example');
		await page.getByTestId('instance-check').click();
		await expect(page.getByText(/n’est pas sécurisée/)).toBeVisible();
	});
	await shoot('03-instance-trouvee', '/fr/instances', title, async () => {
		await page.locator('#instance-url').fill(INSTANCE_URL);
		await page.getByTestId('instance-check').click();
		await expect(page.getByTestId('instance-found')).toBeVisible();
	});
	await page.getByTestId('instance-use').click();
	await expect(page.getByTestId('upcoming-events')).toBeVisible();

	await shoot('04-accueil', '/fr', '[data-testid="upcoming-events"]');
	await shoot('05-menu', '/fr', '[data-testid="upcoming-events"]', () =>
		page.getByRole('button', { name: 'Menu', exact: true }).click()
	);
	await shoot('06-programme', `/fr/e/${SLUG}/schedule`, '[data-testid="session-item"]');
	await shoot('07-plan', `/fr/e/${SLUG}/maps`, title);
	await shoot('08-connexion', '/fr/account/login', '[data-testid="instance-badge"]');
	await shoot('09-connexion-clavier', '/fr/account/login', '[data-testid="instance-badge"]', () =>
		page.locator('input[name="password"]').click()
	);

	await page.locator('input[name="email"]').fill('evenement@demo.invalid');
	await page.locator('input[name="password"]').fill('demonstration');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('logout')).toBeVisible();

	await shoot('10-mon-espace', '/fr/account', title);
	await shoot('11-compte', '/fr/account/settings', '[data-testid="form-submit"]');
	await shoot('12-organisation', '/fr/manage', title);
	await open('/fr/manage/events');
	// Toute la tuile est le lien : son nom comprend les dates et le lieu.
	await page.getByRole('main').getByRole('link').filter({ hasText: EVENT }).first().click();
	await expect(page).toHaveURL(/\/manage\/events\/[^/]+/);
	const event = new URL(page.url()).pathname;
	await shoot('13-evenement', event, title);
	await shoot('14-frise', `${event}/schedule`, title);
	await shoot('15-instances', '/fr/instances', '[data-testid="instance-card"]');
	await shoot('16-fichier', `${event}/registrations`, title, async () => {
		await page
			.getByRole('button', { name: /CSV|Exporter/ })
			.first()
			.click();
		await expect(page.getByTestId('file-handoff')).toBeVisible();
	});

	await app.goOffline();
	await expect(page.getByTestId('offline-banner')).toContainText('n’est pas connecté');
	await shoot('17-hors-ligne-accueil', '/fr', '[data-testid="upcoming-events"]');
	await shoot('18-hors-ligne-compte', '/fr/account/settings', '[data-testid="form-submit"]');
	await shoot('19-hors-ligne-organisation', event, title);

	await app.goOnline();
	await app.stop();
	await app.close();
});
