/**
 * Non-régression de la revue de sécurité du client (docs/reviews/security-client.md), pour ce qui ne
 * se voit que dans un navigateur : onglets, bannières, cadre, routes.
 */
import type { Page } from '@playwright/test';
import { expect, MOCK_ACCOUNTS, MOCK_PASSWORD, test, type MockRole } from './fixtures/index.ts';

const KIT = '/fr/manage/_kit';
const firstRow = (page: Page) => page.getByRole('cell', { name: 'Élément 001', exact: true });

async function logout(page: Page): Promise<void> {
	const direct = page.getByTestId('logout');
	if (!(await direct.isVisible())) await page.getByRole('button', { name: 'Compte' }).click();
	await page.getByText('Se déconnecter').click();
}

async function login(page: Page, role: MockRole): Promise<void> {
	await page.goto('/fr/account/login');
	await page.locator('input[name="email"]').fill(MOCK_ACCOUNTS[role].email);
	await page.locator('input[name="password"]').fill(MOCK_PASSWORD);
	await page.getByTestId('form-submit').click();
	await page.waitForURL(/\/account$/);
}

test('CLI-04 : une déconnexion refusée est annoncée, puis terminée', async ({
	page,
	api,
	loginAs,
	a11y
}) => {
	let refuse = true;
	await page.route('**/api/auth/logout', (route) =>
		refuse ? route.fulfill({ status: 503, json: { status: 503 } }) : route.fallback()
	);
	await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
	await expect(firstRow(page)).toBeVisible();
	await logout(page);

	const notice = page.getByTestId('logout-pending');
	await expect(notice).toBeVisible();
	await expect(page.getByText('Vous êtes déconnecté')).toHaveCount(0);
	await a11y.check();

	// Recharger ne rouvre pas la session, et l'avertissement est encore là.
	await page.reload();
	await expect(notice).toBeVisible();
	expect(api.simulation.account).not.toBeNull();

	refuse = false;
	await notice.getByRole('button').click();
	await expect(notice).toHaveCount(0);
	expect(api.simulation.account).toBeNull();
});

test('CLI-12 : un autre onglet change de compte, la page suit sans mélanger les comptes', async ({
	page,
	context,
	loginAs
}) => {
	await loginAs('eventManager', { personalDevice: true, returnTo: KIT });
	await expect(firstRow(page)).toBeVisible();

	const other = await context.newPage();
	await other.goto(KIT);
	await logout(other);
	await expect(page).toHaveURL(/\/fr\/account\/login/);

	await login(other, 'admin');
	await page.goto('/fr/account');
	await expect(page.getByText(MOCK_ACCOUNTS.admin.displayName).first()).toBeVisible();
});

test('CLI-12 : une saisie en cours reste affichée, et ne part pas sous l’autre compte', async ({
	page,
	context,
	api,
	loginAs,
	a11y
}) => {
	await loginAs('admin', { personalDevice: true, returnTo: '/fr/manage/venues/new' });
	const field = page.locator('input[name="name"]');
	await field.fill('Saisie en cours');
	await page.locator('textarea[name="address"]').fill('1 rue des Lilas');

	const other = await context.newPage();
	await other.goto(KIT);
	await logout(other);
	await login(other, 'participant');

	const notice = page.getByTestId('session-changed');
	await expect(notice).toHaveAttribute('data-reason', 'other-account');
	await expect(field).toHaveValue('Saisie en cours');
	await a11y.check();

	api.clear();
	await page.getByTestId('form-submit').first().click();
	await expect(page.getByText('Rien n’a été envoyé').first()).toBeVisible();
	expect(api.requests.filter((request) => request.method !== 'GET')).toEqual([]);
});

test('CLI-03 : un identifiant de route qui sort de son chemin donne une page introuvable', async ({
	page,
	api,
	loginAs
}) => {
	await loginAs('participant');
	api.clear();
	await page.goto('/fr/account/activities/..%2Fvenues%2F42');
	await expect(page.getByTestId('error-page')).toBeVisible();
	expect(api.requests.filter((request) => request.path.includes('venues'))).toEqual([]);
});

test('CLI-07 : le lien de langue ne porte pas le jeton d’un lien signé', async ({ page }) => {
	await page.goto('/fr/link/registration#token=jeton-secret');
	await expect(page).toHaveURL(/\/link\/registration$/);
	await expect(page.locator('a[hreflang="en"], a[lang="en"]').first()).toBeAttached();
	expect(await page.content()).not.toContain('jeton-secret');
});

test('CLI-11 : la page reste vide dans un cadre', async ({ page }) => {
	await page.goto('/robots.txt');
	await page.evaluate(() => {
		const frame = document.createElement('iframe');
		frame.src = '/fr';
		document.body.append(frame);
	});
	await expect
		.poll(async () => {
			const frame = page.frames().find((candidate) => candidate !== page.mainFrame());
			// Le cadre existe avant son document : ne juger que la page demandée.
			if (!frame?.url().endsWith('/fr')) return undefined;
			return frame
				.evaluate(() => getComputedStyle(document.documentElement).display)
				.catch(() => undefined);
		})
		.toBe('none');
});
