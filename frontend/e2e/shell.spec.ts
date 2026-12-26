import type { Page } from '@playwright/test';
import {
	currentTheme,
	expect,
	expectNoHorizontalScroll,
	MOCK_ACCOUNTS,
	MOCK_PASSWORD,
	setTheme,
	test
} from './fixtures/index.ts';

/**
 * Coquille de l'application (chantier F0) : trois zones sous `/{locale}/`, langue, garde de routes,
 * mise en page de l'organisation, briques d'interface de la vitrine, clavier et accessibilité.
 */
const KIT = '/fr/manage/_kit';
const title = (page: Page) => page.getByTestId('page-title');

test.describe('zones et langue', () => {
	test('le site public s’affiche en accès direct et lit l’instance par la couche réseau', async ({
		page,
		api
	}) => {
		const navigation = await page.goto('/fr');

		expect(navigation?.status()).toBe(200);
		await expect(title(page)).toHaveText('Conventionist');
		await expect(page.getByRole('heading', { level: 2, name: 'À venir' })).toBeVisible();
		await expect(page.locator('html')).toHaveAttribute('lang', 'fr');
		await expect(page).toHaveTitle(/Conventionist/);

		// Toute requête d'API porte l'en-tête client obligatoire.
		expect(api.requests.length).toBeGreaterThan(0);
		expect(api.requests.filter((request) => request.client !== 'web')).toEqual([]);
		await expectNoHorizontalScroll(page);
	});

	test('une URL sans préfixe suit la langue du navigateur, chemin et paramètres conservés', async ({
		page
	}) => {
		await page.goto('/');
		await expect(page).toHaveURL(/\/fr$/);
		await expect(title(page)).toHaveText('Conventionist');

		await page.goto('/account/login?returnTo=%2Ffr%2Faccount');
		await expect(page).toHaveURL(/\/fr\/account\/login\?returnTo=%2Ffr%2Faccount$/);
		await expect(title(page)).toHaveText('Connexion');

		await page.goto('/contact?a=1#ancre');
		await expect(page).toHaveURL(/\/fr\/contact\?a=1#ancre$/);
	});

	test('une URL sans préfixe suit d’abord la langue du compte', async ({ page, loginAs }) => {
		await loginAs('englishSpeaker');
		await page.goto('/account');

		await expect(page).toHaveURL(/\/en\/account$/);
		await expect(title(page)).toHaveText(/^Hello /);
		await expect(page.locator('html')).toHaveAttribute('lang', 'en');
	});

	test('navigateur anglophone : redirigé vers /en', async ({ browser }) => {
		const context = await browser.newContext({ locale: 'en-GB' });
		const page = await context.newPage();

		await page.goto('/');

		await expect(page).toHaveURL(/\/en$/);
		await expect(page.getByTestId('page-title')).toHaveText('Conventionist');
		await context.close();
	});

	test('le sélecteur de langue reste sur la même page, paramètres compris', async ({
		page,
		loginAs
	}) => {
		await loginAs('eventManager');
		await page.goto(`${KIT}?q=005&sort=-capacity`);
		await expect(page.getByTestId('list-total')).toHaveText('1 résultat');

		await page.getByTestId('locale-en').click();

		await expect(page).toHaveURL(/\/en\/manage\/_kit\?q=005&sort=-capacity$/);
		await expect(page.locator('html')).toHaveAttribute('lang', 'en');
		await expect(title(page)).toHaveText('Foundation showcase');
		await expect(page.getByTestId('list-total')).toHaveText('1 result');
	});

	test('site public : le sélecteur de langue reste sur la page', async ({ page }) => {
		await page.goto('/fr/account/login?returnTo=%2Ffr%2Fmanage');

		await page.getByTestId('locale-en').click();

		await expect(page).toHaveURL(/\/en\/account\/login\?returnTo=%2Ffr%2Fmanage$/);
		await expect(title(page)).toHaveText('Sign in');

		// Le choix est retenu pour les URL sans préfixe (visiteur sans compte).
		await page.goto('/');
		await expect(page).toHaveURL(/\/en$/);
	});

	test('une adresse inconnue affiche une page d’erreur dans la langue', async ({ page }) => {
		await page.goto('/fr/cette-page-n-existe-pas');

		await expect(page.getByTestId('error-page')).toBeVisible();
		await expect(page.getByRole('heading', { level: 1 })).toHaveText('Page introuvable');
		await expect(page.locator('html')).toHaveAttribute('lang', 'fr');
		await expect(page.getByRole('link', { name: 'Revenir à l’accueil' })).toHaveAttribute(
			'href',
			'/fr'
		);
	});
});

test.describe('garde de routes', () => {
	test('visiteur anonyme : renvoyé à la connexion, puis ramené à la page demandée', async ({
		page
	}) => {
		await page.goto(`${KIT}?q=005#kit-list-title`);

		await expect(page).toHaveURL(/\/fr\/account\/login\?returnTo=/);
		expect(new URL(page.url()).searchParams.get('returnTo')).toBe(`${KIT}?q=005#kit-list-title`);

		await page.locator('input[name="email"]').fill(MOCK_ACCOUNTS.eventManager.email);
		await page.locator('input[name="password"]').fill(MOCK_PASSWORD);
		await page.getByTestId('form-submit').click();

		await expect(page).toHaveURL(/\/fr\/manage\/_kit\?q=005#kit-list-title$/);
		await expect(page.getByTestId('list-total')).toHaveText('1 résultat');
	});

	test('identifiants refusés : un seul message, la saisie reste', async ({ page }) => {
		await page.goto('/fr/account/login');
		await page.locator('input[name="email"]').fill(MOCK_ACCOUNTS.admin.email);
		await page.locator('input[name="password"]').fill('mauvais mot de passe');
		await page.getByTestId('form-submit').click();

		await expect(page.getByTestId('login-failed')).toContainText('Connexion impossible');
		await expect(page.locator('input[name="email"]')).toHaveValue(MOCK_ACCOUNTS.admin.email);
		await expect(page).toHaveURL(/\/fr\/account\/login$/);
	});

	for (const hostile of [
		'//evil.example/fr',
		'/\\evil.example',
		'https://evil.example/fr/account',
		'javascript:alert(1)',
		'/%2Fevil.example',
		'/%252Fevil.example'
	]) {
		test(`retour après connexion : « ${hostile} » est refusé`, async ({ page }) => {
			await page.goto(`/fr/account/login?returnTo=${encodeURIComponent(hostile)}`);
			await page.locator('input[name="email"]').fill(MOCK_ACCOUNTS.participant.email);
			await page.locator('input[name="password"]').fill(MOCK_PASSWORD);
			await page.getByTestId('form-submit').click();

			await expect(page).toHaveURL(/\/fr\/account$/);
			expect(new URL(page.url()).host).toBe(new URL(test.info().project.use.baseURL!).host);
		});
	}

	test('compte sans droit d’organisation : page « accès refusé » claire', async ({
		page,
		loginAs
	}) => {
		await loginAs('participant');
		await page.goto('/fr/manage');

		await expect(page.getByTestId('access-denied')).toBeVisible();
		await expect(page.getByRole('heading', { level: 1 })).toHaveText('Accès refusé');
		await expect(page.getByTestId('instance')).toHaveCount(0);

		await page.getByRole('link', { name: 'Aller à mon espace' }).click();
		await expect(page).toHaveURL(/\/fr\/account$/);
		await expect(title(page)).toHaveText(/^Bonjour /);
	});

	test('« Mon espace » exige une session ; l’organisation s’ouvre à qui a un droit', async ({
		page,
		loginAs
	}) => {
		await page.goto('/fr/account');
		await expect(page).toHaveURL(/\/fr\/account\/login\?returnTo=%2Ffr%2Faccount$/);

		await loginAs('teamLead');
		await page.goto('/fr/manage');
		await expect(title(page)).toHaveText('Organisation');
		await expect(page.getByTestId('manage-layout')).toBeVisible();
	});
});

test.describe('mise en page de l’organisation', () => {
	test.beforeEach(async ({ loginAs }) => {
		await loginAs('eventManager');
	});

	test('en-tête, menu filtré, fil d’Ariane, titre de page et mode pleine largeur', async ({
		page,
		isMobile
	}) => {
		await page.goto(KIT);

		await expect(page.getByRole('banner')).toContainText(
			// Sur téléphone, l'en-tête n'a la place que du nom de la zone.
			isMobile ? 'Organisation' : 'Conventionist'
		);
		await expect(title(page)).toHaveText('Vitrine du socle');
		await expect(page).toHaveTitle(/Vitrine du socle/);
		await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);

		const trail = page.getByRole('navigation', { name: 'Fil d’Ariane' });
		await expect(trail.getByRole('link', { name: 'Organisation' })).toHaveAttribute(
			'href',
			'/fr/manage'
		);
		await expect(trail).toContainText('Vitrine du socle');

		await expect(page.locator('html')).not.toHaveAttribute('data-manage-full-width', '');
		await page.getByTestId('kit-full-width').locator('label').click();
		await expect(page.locator('html')).toHaveAttribute('data-manage-full-width', '');
		await page.getByTestId('kit-full-width').locator('label').click();
		await expect(page.locator('html')).not.toHaveAttribute('data-manage-full-width', '');

		await expectNoHorizontalScroll(page);
	});

	test('le thème est mémorisé et commun aux trois zones', async ({ page }) => {
		await page.goto('/fr/manage');
		expect(await currentTheme(page)).toBe('white');

		await setTheme(page, 'g100');
		await page.reload();
		await expect(page.locator('html')).toHaveAttribute('theme', 'g100');

		await page.goto('/fr');
		await expect(page.locator('html')).toHaveAttribute('theme', 'g100');
		await setTheme(page, 'white');
		await page.goto('/fr/manage');
		await expect(page.locator('html')).toHaveAttribute('theme', 'white');
	});

	test('liste : recherche, tri, filtre et page vivent dans l’URL et survivent au retour arrière', async ({
		page
	}) => {
		await page.goto(KIT);
		const total = page.getByTestId('list-total');
		await expect(total).toHaveText('65 résultats');

		await page.getByRole('searchbox').fill('Élément 01');
		await expect(page).toHaveURL(/[?&]q=/);
		await expect(total).toHaveText('10 résultats');

		await page.getByTestId('sort-capacity').click();
		await expect(page).toHaveURL(/sort=capacity/);
		await expect(page.getByRole('columnheader', { name: /Capacité/ })).toHaveAttribute(
			'aria-sort',
			'ascending'
		);

		await page.getByTestId('kit-filter-kind').selectOption('jeu');
		await expect(page).toHaveURL(/kind=jeu/);
		await expect(total).toHaveText('3 résultats');

		// Rechargement : même état (lien partageable).
		await page.reload();
		await expect(total).toHaveText('3 résultats');
		await expect(page.getByRole('searchbox')).toHaveValue('Élément 01');
		await expect(page.getByTestId('kit-filter-kind')).toHaveValue('jeu');

		await page.getByRole('button', { name: 'Réinitialiser les filtres' }).click();
		await expect(total).toHaveText('65 résultats');

		await page.getByRole('button', { name: 'Page suivante' }).click();
		await expect(page).toHaveURL(/page=2/);
		await expect(page.getByText('31–60 sur 65')).toBeVisible();

		await page.goBack();
		await expect(page).not.toHaveURL(/page=2/);
		await expect(page.getByText('1–30 sur 65')).toBeVisible();
	});

	test('formulaire : erreurs 422 rattachées aux champs, récapitulatif focalisé, puis succès', async ({
		page,
		api
	}) => {
		await page.goto(KIT);
		const form = page.getByTestId('form').first();
		const name = form.locator('input[name="name"]');

		await name.fill('x'.repeat(41));
		await form.getByTestId('form-submit').click();

		const summary = form.getByTestId('form-error-summary');
		await expect(summary).toBeFocused();
		await expect(summary).toContainText('Nom');
		await expect(name).toHaveAttribute('aria-invalid', 'true');
		const described = await name.getAttribute('aria-describedby');
		await expect(page.locator(`[id="${described?.split(' ')[0]}"]`)).not.toBeEmpty();
		// La saisie est conservée.
		await expect(name).toHaveValue('x'.repeat(41));

		await summary.getByRole('link').first().click();
		await expect(name).toBeFocused();

		await name.fill('Nouvel élément');
		await form.getByTestId('form-submit').click();

		await expect(page.getByText('« Nouvel élément » a été enregistré.')).toBeVisible();
		expect(api.simulation.items.some((item) => item.name === 'Nouvel élément')).toBe(true);
		await expect(form.getByTestId('form-error-summary')).toHaveCount(0);
	});

	test('formulaire : objet modifié ailleurs (stale_object) → avertissement, saisie conservée', async ({
		page
	}) => {
		await page.goto(KIT);
		await page.getByTestId('kit-edit-kit-001').click();
		const form = page.getByTestId('form').first();
		const name = form.locator('input[name="name"]');
		await expect(name).toHaveValue('Élément 001');

		await page.getByTestId('kit-touch').click();
		await name.fill('Ma version');
		await form.getByTestId('form-submit').click();

		await expect(form.getByTestId('form-stale')).toBeVisible();
		await expect(name).toHaveValue('Ma version');
	});

	test('suppression : la confirmation nomme l’objet ; annuler ne supprime rien', async ({
		page,
		api
	}) => {
		await page.goto(KIT);
		await expect(page.getByRole('cell', { name: 'Élément 002', exact: true })).toBeVisible();

		await page.getByTestId('kit-delete-kit-002').click();
		const dialog = page.getByRole('dialog');
		await expect(dialog).toBeVisible();
		await expect(dialog).toContainText('Élément 002');
		await page.keyboard.press('Escape');
		await expect(dialog).toBeHidden();
		expect(api.simulation.items.some((item) => item.id === 'kit-002')).toBe(true);

		await page.getByTestId('kit-delete-kit-002').click();
		await dialog.getByRole('button', { name: 'Confirmer' }).click();

		await expect(page.getByText('« Élément 002 » a été supprimé.')).toBeVisible();
		await expect(page.getByRole('cell', { name: 'Élément 002', exact: true })).toHaveCount(0);
		expect(api.simulation.items.some((item) => item.id === 'kit-002')).toBe(false);
	});

	test('action sensible : la réauthentification est demandée, puis l’action rejouée', async ({
		page
	}) => {
		await page.goto(KIT);
		await page.getByTestId('kit-sensitive').click();

		const modal = page.getByTestId('reauth-modal');
		await expect(modal.getByRole('dialog')).toBeVisible();
		await modal.locator('input[type="password"]').fill('mauvais');
		await modal.getByRole('button', { name: 'Confirmer' }).click();
		await expect(modal).toContainText('refusé');

		await modal.locator('input[type="password"]').fill(MOCK_PASSWORD);
		await modal.getByRole('button', { name: 'Confirmer' }).click();

		await expect(page.getByTestId('kit-sensitive-done')).toBeVisible();
	});

	test('HTML venu de l’API : assaini côté client, rien ne s’exécute', async ({ page }) => {
		const dialogs: string[] = [];
		page.on('dialog', (dialog) => {
			dialogs.push(dialog.message());
			void dialog.dismiss();
		});
		await page.goto(KIT);

		const rich = page.getByTestId('rich-text').first();
		await expect(rich).not.toBeEmpty();
		expect(
			await rich.locator('script, img, iframe, svg, style, [onclick], [onerror]').count()
		).toBe(0);
		for (const href of await rich
			.locator('a')
			.evaluateAll((links) => links.map((link) => link.getAttribute('href') ?? ''))) {
			expect(href).toMatch(/^(https:|mailto:)/);
		}
		expect(await page.evaluate(() => (window as { __xss?: unknown }).__xss)).toBeUndefined();
		expect(dialogs).toEqual([]);
	});

	test('heure de l’évènement : saisie dans le fuseau de l’évènement, pas de l’appareil', async ({
		browser,
		api
	}) => {
		// Appareil à Tokyo, évènement à Paris.
		const context = await browser.newContext({ timezoneId: 'Asia/Tokyo', locale: 'fr-FR' });
		const page = await context.newPage();
		await context.route(
			(url) => url.pathname.startsWith('/api/'),
			async (route) => {
				const url = new URL(route.request().url());
				const simulated = api.simulation.handle({
					method: route.request().method(),
					path: url.pathname,
					query: url.searchParams,
					body: undefined
				});
				if (!simulated) return route.fallback();
				return route.fulfill({
					status: simulated.status,
					headers: simulated.headers,
					body: simulated.bytes ? Buffer.from(simulated.bytes) : JSON.stringify(simulated.body)
				});
			}
		);
		api.simulation.signIn('eventManager');
		await page.goto(KIT);

		const field = page.locator('#kit-datetime');
		await field.fill('2027-07-14T09:30');
		await expect(page.getByTestId('kit-datetime-value')).toHaveText('2027-07-14T09:30:00+02:00');
		await expect(page.locator('#kit-datetime-zone')).toContainText('Europe/Paris');

		// Heure inexistante (passage à l'heure d'été) : refusée, avec un message.
		await field.fill('2027-03-28T02:30');
		await expect(page.getByTestId('datetime-field').filter({ has: field })).toContainText(
			'n’existe pas'
		);
		await context.close();
	});
});

test.describe('clavier', () => {
	test('site public : le premier Tab atteint le lien d’évitement, qui mène au contenu', async ({
		page,
		browserName
	}) => {
		test.skip(browserName === 'webkit', 'Tab ne parcourt pas les liens par défaut dans Safari');
		await page.goto('/fr');
		await expect(title(page)).toBeVisible();

		await page.keyboard.press('Tab');
		const skip = page.getByRole('link', { name: 'Aller au contenu' });
		await expect(skip).toBeFocused();
		await expect(skip).toBeInViewport();

		await page.keyboard.press('Enter');
		await expect(page.locator('#main-content')).toBeFocused();
	});

	test('organisation : lien d’évitement traduit, puis menu et page atteignables au clavier', async ({
		page,
		loginAs,
		browserName
	}) => {
		test.skip(browserName === 'webkit', 'Tab ne parcourt pas les liens par défaut dans Safari');
		await loginAs('eventManager');
		await page.goto(KIT);
		await expect(title(page)).toBeVisible();

		await page.keyboard.press('Tab');
		const skip = page.getByRole('link', { name: 'Aller au contenu' });
		await expect(skip).toBeFocused();
		await page.keyboard.press('Enter');
		await expect(page.locator('#main-content')).toBeFocused();

		// Depuis le contenu, le premier contrôle atteint est dans la page, pas dans le menu.
		await page.keyboard.press('Tab');
		const inMain = await page.evaluate(
			() => document.activeElement?.closest('#main-content') !== null
		);
		expect(inMain).toBe(true);
		// Le focus est visible.
		const outline = await page.evaluate(() => {
			const style = getComputedStyle(document.activeElement as Element);
			return style.outlineStyle !== 'none' || style.boxShadow !== 'none';
		});
		expect(outline).toBe(true);
	});

	test('connexion entièrement au clavier', async ({ page, browserName }) => {
		test.skip(browserName === 'webkit', 'Tab ne parcourt pas les liens par défaut dans Safari');
		await page.goto('/fr/account/login');
		await page.locator('input[name="email"]').focus();
		await page.keyboard.type(MOCK_ACCOUNTS.participant.email);
		await page.keyboard.press('Tab');
		await page.keyboard.type(MOCK_PASSWORD);
		await page.keyboard.press('Enter');

		await expect(page).toHaveURL(/\/fr\/account$/);
		await expect(page.getByTestId('account-cache-mode')).toContainText('ne sont pas conservés');
	});
});

test.describe('accessibilité (axe, thèmes clair et sombre)', () => {
	test('site public', async ({ page, a11y }) => {
		await page.goto('/fr');
		await expect(title(page)).toHaveText('Conventionist');
		await a11y.check();
	});

	test('connexion, avec erreurs affichées', async ({ page, a11y }) => {
		await page.goto('/fr/account/login');
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('form-error-summary')).toBeVisible();
		await a11y.check();
	});

	test('« Mon espace »', async ({ page, loginAs, a11y }) => {
		await loginAs('participant');
		await page.goto('/fr/account');
		await expect(page.getByTestId('account-cache-mode')).toBeVisible();
		await a11y.check();
	});

	test('accès refusé', async ({ page, loginAs, a11y }) => {
		await loginAs('participant');
		await page.goto('/fr/manage');
		await expect(page.getByTestId('access-denied')).toBeVisible();
		await a11y.check();
	});

	test('organisation : accueil', async ({ page, loginAs, a11y }) => {
		await loginAs('eventManager');
		await page.goto('/fr/manage');
		await expect(page.getByTestId('home-start')).toBeVisible();
		await a11y.check();
	});

	test('organisation : vitrine (liste, formulaire, états, contenus)', async ({
		page,
		loginAs,
		a11y
	}) => {
		await loginAs('eventManager');
		await page.goto(KIT);
		await expect(page.getByTestId('list-total')).toHaveText('65 résultats');
		await expect(page.getByTestId('api-image')).toBeVisible();
		await a11y.check();
	});

	test('organisation : formulaire en erreur et modale de confirmation', async ({
		page,
		loginAs,
		a11y
	}) => {
		await loginAs('eventManager');
		await page.goto(KIT);
		const form = page.getByTestId('form').first();
		await form.locator('input[name="name"]').fill('x'.repeat(41));
		await form.getByTestId('form-submit').click();
		await expect(form.getByTestId('form-error-summary')).toBeVisible();
		await a11y.check();

		await page.getByTestId('kit-delete-kit-001').click();
		await expect(page.getByRole('dialog')).toBeVisible();
		await a11y.check({ themes: ['white'] });
	});

	test('hors ligne : bandeau et page non disponible', async ({
		page,
		loginAs,
		network,
		a11y,
		browserName
	}) => {
		test.skip(browserName === 'webkit', 'Hors ligne vérifié sur Chromium et Firefox');
		await loginAs('eventManager');
		await page.goto(KIT);
		await expect(page.getByTestId('list-total')).toHaveText('65 résultats');

		await network.goOffline();
		await expect(page.getByTestId('offline-banner')).toBeVisible();
		await page.getByTestId('sort-capacity').click();
		await expect(page.getByTestId('offline-unavailable').first()).toBeVisible();
		await a11y.check();
	});

	test('page d’erreur', async ({ page, a11y }) => {
		await page.goto('/fr/cette-page-n-existe-pas');
		await expect(page.getByTestId('error-page')).toBeVisible();
		await a11y.check({ themes: ['white'] });
	});
});
