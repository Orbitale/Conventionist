/** Site public : accueil, programme, séances, plans, hors ligne (FS PUB-01 à PUB-11, HL-02 à HL-05). */
import {
	at,
	createFestival,
	expect,
	expectNoHorizontalScroll,
	test,
	waitForServiceWorker
} from './public-support.ts';

const preloaded = 'html[data-preload="done"]';

test('de l’accueil à l’évènement : infos pratiques et rubriques', async ({
	page,
	festival,
	a11y
}) => {
	// En fin de suite, l'accueil compte des centaines d'évènements à dérouler.
	test.setTimeout(90_000);
	await page.goto('/fr');
	const card = page.getByTestId('event-card').filter({ hasText: festival.name });
	// L'accueil est paginé : d'autres tests créent aussi des évènements.
	const more = page.getByRole('button', { name: 'Afficher plus d’évènements' }).first();
	await expect(async () => {
		if (!(await card.isVisible())) await more.click({ timeout: 1_000 });
		await expect(card).toBeVisible({ timeout: 2_000 });
	}).toPass();
	await expectNoHorizontalScroll(page);
	await card.getByRole('link').click();

	await expect(page.getByTestId('page-title')).toHaveText(festival.name);
	await expect(page.getByTestId('event-practical')).toContainText('1 place du Marché');
	await expect(page.getByTestId('event-practical')).toContainText('Accessibilité');
	// Plans et extrait du programme du jour sont sur la page même (PUB-02).
	await expect(page.getByTestId('event-maps').getByTestId('map-legend-entry')).toHaveCount(3);
	await expect(page.getByTestId('event-excerpt').getByTestId('session-item').first()).toBeVisible();
	await expect(page.getByTestId('event-nav').getByRole('link')).toHaveText([
		'Infos pratiques',
		'Programme',
		'Plans',
		'Devenir bénévole'
	]);
	await expectNoHorizontalScroll(page);
	await a11y.check();
});

test('programme sur plusieurs jours : onglets, minuit, annulée, complète', async ({
	page,
	festival,
	a11y
}) => {
	const [, today, tomorrow, last] = festival.days;
	await page.goto(`/fr/e/${festival.slug}/schedule`);

	// Pendant l'évènement, le jour courant s'ouvre tout seul (PUB-03).
	const day = page.getByTestId('schedule-day');
	const list = page.getByTestId('schedule-list');
	await expect(day).toHaveAttribute('data-day', today);
	await expect(page.getByRole('tab')).toHaveCount(4);
	await expect(page.getByRole('tab', { selected: true })).toContainText('Aujourd’hui');
	await expect(page.getByTestId('timezone')).toContainText('Europe/Paris');

	// La séance qui passe minuit reste au jour où elle commence.
	await expect(list.getByRole('link')).toHaveCount(3);
	await expect(
		list.getByRole('link', {
			name: /^22:00–01:00 le lendemain, Nocturne, Jeu de société, Rez-de-chaussée › Salle Ada/
		})
	).toBeVisible();
	await a11y.check();

	await page.getByRole('tab').nth(2).click();
	await expect(page).toHaveURL(new RegExp(`day=${tomorrow}`));
	await expect(list.getByTestId('session-item')).toHaveCount(3);
	await expect(list).not.toContainText('Nocturne');
	const cancelled = list.getByTestId('session-item').filter({ hasText: 'Atelier annulé' });
	await expect(cancelled.getByTestId('session-state')).toHaveText('Annulée');
	await expect(cancelled).toContainText('Intervenante malade.');
	await expect(
		list
			.getByTestId('session-item')
			.filter({ hasText: 'Petite salle comble' })
			.getByTestId('session-state')
	).toHaveText('Complet');

	// L'adresse se partage : elle rouvre le même jour.
	await page.reload();
	await expect(day).toHaveAttribute('data-day', tomorrow);
	await page.goto(`/fr/e/${festival.slug}/schedule?day=${last}`);
	await expect(page.getByTestId('empty-state')).toContainText('Aucune séance ce jour-là');
	await expectNoHorizontalScroll(page);
});

test('en ce moment et à suivre', async ({ page, festival, freezeClock }) => {
	await freezeClock(at(festival.days[1], '12:00'));
	await page.goto(`/fr/e/${festival.slug}/schedule`);
	await expect(page.getByTestId('schedule-now')).toContainText('Démonstration');
	// La page s'ouvre en haut : le fil d'Ariane et les onglets ne sont pas cachés sous l'en-tête.
	expect(await page.evaluate(() => window.scrollY)).toBe(0);
	await expect(page.getByTestId('schedule-next')).toContainText('Écrire des mondes');
	await expect(page.getByTestId('schedule-next')).not.toContainText('Nocturne');
	// Un autre jour n'a ni l'un ni l'autre.
	await page.getByRole('tab').nth(2).click();
	await expect(page.getByTestId('schedule-live')).toHaveCount(0);
});

test('filtres dans l’adresse', async ({ page, festival, isMobile }) => {
	await page.goto(`/fr/e/${festival.slug}/schedule`);
	const items = page.getByTestId('schedule-list').getByTestId('session-item');
	await expect(items).toHaveCount(3);
	if (isMobile) await page.getByTestId('filters-toggle').click();

	const filters = page.getByTestId('schedule-filters');
	await filters.getByRole('searchbox').pressSequentially('ecrire des');
	await expect(items).toHaveCount(1);
	await expect(page).toHaveURL(/q=ecrire\+des/);
	await filters.getByRole('searchbox').fill('');
	await expect(items).toHaveCount(3);

	await filters.getByLabel('Type d’activité').selectOption('board_game');
	await expect(items).toHaveCount(1);
	await expect(page).toHaveURL(/type=board_game/);
	await page.reload();
	await expect(items).toHaveCount(1);
	await expect(page.getByTestId('schedule-count')).toHaveText('1 séance');

	if (isMobile) await page.getByTestId('filters-toggle').click();
	await filters.getByLabel('Type d’activité').selectOption('');
	await filters.getByLabel('Public').selectOption('Adultes');
	await expect(items).toHaveCount(1);
	await filters.getByLabel('Public').selectOption('');
	// Un étage comprend ses salles.
	await filters.getByLabel('Lieu').selectOption({ label: 'Rez-de-chaussée' });
	await expect(items).toHaveCount(3);
	await page.getByRole('tab').nth(2).click();
	await expect(items).toHaveCount(3);
	await filters.getByText('Avec des places disponibles').click();
	await expect(items).toHaveCount(1);
});

test('programme pas encore publié : message clair, plans déjà visibles', async ({
	page,
	organizer
}) => {
	const event = await createFestival(organizer, { schedule: false });
	for (const path of ['schedule', `locations/${event.locations.hall}`]) {
		await page.goto(`/fr/e/${event.slug}/${path}`);
		await expect(page.getByTestId('empty-state')).toContainText(
			'Le programme n’est pas encore publié'
		);
	}
	// Les plans affichés n'attendent pas le programme, mais ne mènent nulle part (PUB-02, EVT-14).
	await page.goto(`/fr/e/${event.slug}`);
	await expect(page.getByTestId('event-program')).toContainText('Programme à venir');
	await expect(page.getByTestId('event-maps').getByTestId('map-legend-entry')).toHaveCount(3);
	await page.getByTestId('event-nav').getByRole('link', { name: 'Plans' }).click();
	await expect(page.getByTestId('map-legend-entry')).toHaveCount(3);
	await expect(page.getByTestId('map-legend').getByRole('link')).toHaveCount(0);

	await page.goto('/fr/e/nexiste-pas');
	await expect(page.getByTestId('page-title')).toHaveText('Évènement introuvable');
});

test('du plan au programme de la salle, sur toute la durée', async ({ page, festival, a11y }) => {
	// Deux audits d'accessibilité complets dans le même parcours.
	test.slow();
	await page.goto(`/fr/e/${festival.slug}/maps`);
	const legend = page.getByTestId('map-legend-entry');
	// PLAN-09 : une seule liste, triée par numéro, noms complets.
	await expect(legend).toHaveCount(3);
	const numbers = await legend.evaluateAll((items) =>
		items.map((item) => Number(item.getAttribute('data-number')))
	);
	expect(numbers).toEqual([...numbers].sort((a, b) => a - b));
	await expect(legend.filter({ hasText: 'Rez-de-chaussée › Grande salle › Stand A' })).toHaveCount(
		1
	);
	await expect(page.getByTestId('map-plan').getByTestId('api-image')).toBeVisible();
	await expectNoHorizontalScroll(page);
	await a11y.check();

	const number = await legend.filter({ hasText: 'Salle Ada' }).getAttribute('data-number');
	await page.locator(`[data-testid="map-pin"][data-number="${number}"]`).click();
	await expect(page.getByTestId('page-title')).toHaveText('Salle Ada');
	const schedule = page.getByTestId('location-schedule');
	await expect(schedule.getByTestId('session-item')).toHaveCount(3);
	await expect(schedule.getByRole('heading', { level: 2 })).toHaveCount(2);

	// Le stand montre aussi ce qui se passe dans toute la salle, en le disant.
	await page.goto(`/fr/e/${festival.slug}/locations/${festival.locations.booth}`);
	await expect(schedule).toContainText('Concerne tout l’espace « Rez-de-chaussée › Grande salle »');
	await a11y.check();
});

test('d’une séance à son emplacement sur le plan, puis impression du plan seul', async ({
	page,
	festival
}) => {
	await page.addInitScript(() => {
		window.print = () => void (document.documentElement.dataset.printed = 'yes');
	});
	await page.goto(`/fr/e/${festival.slug}/sessions/${festival.sessions.open}`);
	await page.getByTestId('place-link').click();
	await expect(page).toHaveURL(new RegExp(`location=${festival.locations.ada}`));
	// Reste désigné même si le pointeur survole un autre emplacement en arrivant.
	await expect(page.getByTestId('map-legend').locator('[aria-current="location"]')).toContainText(
		'Salle Ada'
	);
	await expect(
		page.locator('[data-testid="map-pin"].active').filter({ hasText: 'Salle Ada' })
	).toBeVisible();

	await page.getByTestId('map-print').click();
	await expect(page.locator('html[data-printed="yes"]')).toBeAttached();
	await page.emulateMedia({ media: 'print' });
	await expect(page.getByTestId('map-plan')).toBeVisible();
	await expect(page.getByTestId('map-legend')).toBeVisible();
	await expect(page.getByTestId('event-nav')).toBeHidden();
	await expect(page.getByTestId('map-print')).toBeHidden();

	// Sur la page de l'évènement, Ctrl+P imprime la page, pas le plan seul.
	await page.emulateMedia({ media: 'screen' });
	await page.goto(`/fr/e/${festival.slug}`);
	await expect(page.getByTestId('map-plan')).toBeVisible();
	await page.emulateMedia({ media: 'print' });
	await expect(page.getByTestId('event-practical')).toBeVisible();
});

test('export du plan en PNG', async ({ page, festival }) => {
	await page.goto(`/fr/e/${festival.slug}/maps`);
	const download = page.waitForEvent('download');
	await page.getByRole('button', { name: 'Exporter en PNG' }).click();
	expect((await download).suggestedFilename()).toMatch(/^plan-.*\.png$/);
});

test('hors ligne : programme et plan déjà vus lisibles, formulaires expliqués', async ({
	page,
	festival,
	network,
	api,
	browserName
}) => {
	test.skip(browserName === 'webkit', 'Service worker bloqué par Playwright sur WebKit.');
	await page.goto(`/fr/e/${festival.slug}/schedule`);
	await waitForServiceWorker(page);
	await expect(page.locator(preloaded)).toBeAttached({ timeout: 30_000 });
	await network.goOffline();

	// Un jour jamais ouvert, une fiche et un plan jamais vus : préchargés (HL-05 a).
	await page.getByRole('tab').nth(2).click();
	const open = page.getByTestId('schedule-list').getByRole('link', { name: /Table ouverte/ });
	await open.click();
	await expect(page.getByTestId('page-title')).toHaveText('Table ouverte');
	await expect(page.getByTestId('form-submit')).toBeDisabled();
	await expect(page.getByTestId('form-offline-help')).toBeVisible();

	await page.getByTestId('event-nav').getByRole('link', { name: 'Plans' }).click();
	await expect(page.getByTestId('map-legend-entry')).toHaveCount(3);
	await expect(page.getByTestId('map-plan').getByTestId('api-image')).toBeVisible();
	expect(api.offlineWrites()).toEqual([]);
});

test('en anglais, avec un appareil à une autre heure', async ({ browser, baseURL, festival }) => {
	const context = await browser.newContext({
		baseURL,
		timezoneId: 'America/New_York',
		locale: 'en'
	});
	const page = await context.newPage();
	await page.goto(`/en/e/${festival.slug}/schedule?day=${festival.days[1]}`);
	await expect(page.getByTestId('timezone-differs')).toContainText('New York');
	await expect(page.getByTestId('schedule-list').getByRole('link').first()).toHaveAccessibleName(
		/^11:30–13:00, Démonstration/
	);
	await context.close();
});

test('textes légaux, confidentialité et contact', async ({ page, api, a11y }) => {
	api.useRealBackend();
	for (const [path, title] of [
		['legal', 'Mentions légales'],
		['privacy', 'Politique de confidentialité'],
		['contact', 'Contact']
	]) {
		await page.goto('/fr');
		await page.getByRole('contentinfo').getByRole('link', { name: title }).click();
		await expect(page).toHaveURL(new RegExp(`/fr/${path}$`));
		await expect(page.getByTestId('page-title')).toHaveText(title ?? '');
	}
	await a11y.check();
});
