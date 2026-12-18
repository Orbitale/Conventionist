/** Programme (FS PROG-xx) contre le vrai backend : frise, vue liste au clavier, séries, séances. */
import type { Page } from '@playwright/test';
import {
	createEvent,
	createSession,
	createSlot,
	createVenue,
	DAY1,
	DAY2,
	eventUrl,
	expect,
	expectPageFits,
	modalPrimary,
	test,
	title,
	toast
} from './fixtures/events.ts';

// Parcours complets contre le vrai backend : 30 s ne suffisent pas sur une machine chargée.
test.describe.configure({ timeout: 90_000 });

const planning = (event: { id: string }, view: 'grid' | 'list', day = DAY1) =>
	eventUrl(event, `/schedule?day=${day}&view=${view}`);
const row = (page: Page, id: string) => page.locator(`[data-testid="slot-row"][data-slot="${id}"]`);

/** Avance au clavier jusqu'à ce que l'élément ait le focus. */
async function tabTo(page: Page, text: RegExp | string, max = 60) {
	for (let step = 0; step < max; step += 1) {
		await page.keyboard.press('Tab');
		const label = await page.evaluate(() => {
			const element = document.activeElement as HTMLElement | null;
			const labels = (element as HTMLInputElement | null)?.labels;
			return (
				labels?.[0]?.textContent ??
				element?.getAttribute('aria-label') ??
				element?.textContent ??
				''
			).trim();
		});
		if (typeof text === 'string' ? label.startsWith(text) : text.test(label)) return;
	}
	throw new Error(`« ${String(text)} » jamais atteint au clavier.`);
}

test('vue par défaut : frise sur grand écran, liste sur téléphone', async ({
	page,
	loginAs,
	api,
	isMobile
}) => {
	await loginAs('admin', { real: true });
	const event = await createEvent(api.client());
	await createSlot(api.client(), event, event.venue.a1, '10:00', '12:00');
	await page.goto(eventUrl(event, '/schedule'));
	await expect(page.getByTestId(isMobile ? 'schedule-list' : 'schedule-grid')).toBeVisible();
	await expect(page.getByTestId(isMobile ? 'schedule-grid' : 'schedule-list')).toHaveCount(0);
});

test('clavier seul, vue liste : placer une activité puis déplacer le créneau', async ({
	page,
	loginAs,
	api,
	isMobile,
	browserName
}) => {
	test.skip(isMobile || browserName === 'webkit', 'Parcours au clavier : bureau');
	await loginAs('admin', { real: true });
	const event = await createEvent(api.client());
	await createSlot(api.client(), event, event.venue.a1, '10:00', '12:00');
	await page.goto(planning(event, 'list'));
	await expect(page.getByTestId('slot-row')).toHaveCount(1);

	await tabTo(page, 'Créneau vide : placer une activité');
	await page.keyboard.press('Enter');
	await expect(title(page)).toHaveText('Créneau vide');
	await tabTo(page, /D’une proposition reçue|D’une nouvelle activité/);
	await page.keyboard.press('ArrowDown');
	await page.keyboard.press('ArrowDown');
	await tabTo(page, 'Nom de l’activité');
	await page.keyboard.type('Atelier au clavier');
	await tabTo(page, 'Créer et placer l’activité');
	await page.keyboard.press('Enter');
	await expect(toast(page, 'L’activité est placée')).toBeVisible();

	await page.goto(planning(event, 'list'));
	await expect(page.getByTestId('slot-row')).toContainText('Atelier au clavier');
	await tabTo(page, 'Modifier le créneau');
	await page.keyboard.press('Enter');
	await tabTo(page, 'Emplacement');
	await page.keyboard.press('ArrowDown');
	await tabTo(page, 'Enregistrer');
	await page.keyboard.press('Enter');
	await expect(toast(page, 'Le créneau est enregistré')).toBeVisible();
	await page.goto(planning(event, 'list'));
	await expect(page.getByTestId('slot-row')).toContainText('Stand A2');
});

test('frise : glisser une séance montre les conséquences avant de valider ; un conflit est nommé et refusé', async ({
	page,
	loginAs,
	api,
	isMobile
}) => {
	test.skip(isMobile, 'Glisser-déposer : bureau');
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const slot = await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	const session = await createSession(client, slot, 'Tournoi');
	await createSession(
		client,
		await createSlot(client, event, event.venue.a2, '10:00', '12:00'),
		'Démonstration'
	);
	await client.expect(201, 'POST', `/api/sessions/${session.id}/registrations`, {
		name: 'Camille',
		partySize: 2
	});
	await page.goto(planning(event, 'grid'));
	const item = page.locator('.ec-event.item', { hasText: 'Tournoi' });
	const other = page.locator('.ec-event.item', { hasText: 'Démonstration' });
	await expect(item).toBeVisible();

	await page
		.getByTestId('schedule-grid')
		.evaluate((grid) => grid.scrollIntoView({ block: 'start' }));
	const drag = async (dx: number, dy: number) => {
		const box = await item.boundingBox();
		if (!box) throw new Error('Créneau non affiché.');
		const from = { x: box.x + box.width / 2, y: box.y + 20 };
		await page.mouse.move(from.x, from.y);
		await page.mouse.down();
		await page.mouse.move(from.x + dx / 2, from.y + dy / 2, { steps: 5 });
		await page.mouse.move(from.x + dx, from.y + dy, { steps: 5 });
		await page.mouse.up();
	};
	const start = await item.boundingBox();
	const target = await other.boundingBox();
	if (!start || !target) throw new Error('Créneaux non affichés.');

	await drag(target.x - start.x, 28);
	const modal = page.getByTestId('move-slot-modal');
	await expect(modal).toContainText('Démonstration');
	await expect(modal).toContainText('1 inscription (2 personnes)');
	await modalPrimary(page).click();
	await expect(modal).toContainText('Refusé');
	await page.keyboard.press('Escape');
	await expect(item).toContainText('10:00');

	// Une heure plus tard au même endroit : accepté.
	await drag(0, 56);
	await expect(page.getByTestId('change-impact')).toBeVisible();
	await modalPrimary(page).click();
	await expect(toast(page, 'Le déplacement est enregistré')).toBeVisible();
	await expect(item).toContainText('11:00');
});

test('heure répétée au passage à l’heure d’hiver : l’occurrence enregistrée est montrée et se change', async ({
	page,
	loginAs,
	api
}) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const venue = await createVenue(client, `Nuit d’hiver ${Date.now().toString(36)}`);
	const event = (await client.expect(201, 'POST', '/api/events', {
		name: 'Nuit d’hiver',
		venueId: venue.id,
		startsAt: '2027-10-30T18:00:00+02:00',
		endsAt: '2027-10-31T12:00:00+01:00',
		timezone: 'Europe/Paris',
		description: '',
		proposalsOpen: false,
		registrationsOpen: false
	})) as { id: string };
	const slot = (await client.expect(201, 'POST', `/api/events/${event.id}/time-slots`, {
		locationId: venue.a1,
		// 2 h 30 pour la SECONDE fois.
		startsAt: '2027-10-31T02:30:00+01:00',
		endsAt: '2027-10-31T05:00:00+01:00'
	})) as { id: string };
	await page.goto(eventUrl(event, `/schedule/slots/${slot.id}`));
	const first = page.getByRole('radio', { name: /^La première/ });
	// L'autre borne (5 h) n'est pas ambiguë : le choix n'est proposé qu'une fois.
	await expect(first).toHaveCount(1);
	await expect(page.getByRole('radio', { name: /^La seconde/ })).toBeChecked();
	await first.check({ force: true });
	await page.getByRole('button', { name: 'Enregistrer' }).click();
	await expect(toast(page, 'Le créneau est enregistré')).toBeVisible();
	const saved = (await client.expect(200, 'GET', `/api/time-slots/${slot.id}`)) as {
		startsAt: string;
	};
	expect(Date.parse(saved.startsAt)).toBe(Date.parse('2027-10-31T02:30:00+02:00'));
});

test('série de créneaux : aperçu, créneaux ignorés, création', async ({ page, loginAs, api }) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	await page.goto(eventUrl(event, '/schedule/series'));
	await page.getByText('Rez-de-chaussée › Grande salle › Stand A1').click();
	await page.getByText('Rez-de-chaussée › Grande salle › Stand A2').click();
	await page.getByLabel('De', { exact: true }).fill('10:00');
	await page.getByLabel('À', { exact: true }).fill('16:00');
	await page.getByLabel('Durée (minutes)').fill('120');
	await page.getByRole('button', { name: 'Voir l’aperçu' }).click();
	await expect(page.getByTestId('series-preview')).toContainText('5 créneaux à créer');
	await expect(page.getByTestId('series-preview')).toContainText('1 créneau ignoré');
	await page.getByTestId('series-create').click();
	await expect(toast(page, '5 créneaux sont créés')).toBeVisible();
	await page.goto(planning(event, 'list'));
	await expect(page.getByTestId('slot-row')).toHaveCount(6);
});

test('« occupe tout l’emplacement » : la salle entière bloque ses stands, sauf si on la partage', async ({
	page,
	loginAs,
	api
}) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const hall = await createSlot(client, event, event.venue.hall, '10:00', '12:00');
	await page.goto(eventUrl(event, `/schedule/slots/new?day=${DAY1}&location=${event.venue.a1}`));
	await page.getByLabel('Début').fill(`${DAY1}T10:00`);
	await page.getByLabel('Fin', { exact: true }).fill(`${DAY1}T12:00`);
	await expect(page.getByTestId('conflict-list')).toContainText('Grande salle');

	await page.goto(eventUrl(event, `/schedule/slots/${hall.id}?day=${DAY1}`));
	await page.getByText('Occupe tout l’emplacement').click();
	await page.getByTestId('form-submit').click();
	await expect(toast(page, 'Le créneau est enregistré')).toBeVisible();

	await page.goto(eventUrl(event, `/schedule/slots/new?day=${DAY1}&location=${event.venue.a1}`));
	await page.getByLabel('Début').fill(`${DAY1}T10:00`);
	await page.getByLabel('Fin', { exact: true }).fill(`${DAY1}T12:00`);
	await expect(page.getByTestId('conflict-list')).toHaveCount(0);
	await page.getByTestId('form-submit').click();
	await expect(toast(page, 'Le créneau est créé')).toBeVisible();
});

test('séance : la déplacer vers un autre créneau, puis l’annuler avec un message', async ({
	page,
	loginAs,
	api
}) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const from = await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	const to = await createSlot(client, event, event.venue.a2, '14:00', '16:00');
	const session = await createSession(client, from, 'Partie mobile');
	await page.goto(eventUrl(event, `/schedule/sessions/${session.id}`));
	const move = page.getByTestId('move-session');
	await move.getByText(/14:00–16:00/).click();
	await page.getByTestId('session-move').click();
	await expect(page.getByTestId('session-summary')).toContainText('Stand A2');

	await page.getByTestId('session-cancel').click();
	await page.getByLabel(/^Motif/).fill('Animatrice souffrante');
	await modalPrimary(page).click();
	await expect(page.getByTestId('session-summary')).toContainText('Animatrice souffrante');
	await page.goto(planning(event, 'list'));
	await expect(row(page, to.id)).toContainText('Créneau vide');

	// Un créneau vide se supprime, après confirmation.
	await page.goto(eventUrl(event, `/schedule/slots/${from.id}?day=${DAY1}`));
	await page.getByTestId('slot-delete').click();
	await modalPrimary(page).click();
	await expect(toast(page, 'Le créneau est supprimé')).toBeVisible();
});

test('accessibilité et largeur des écrans du programme', async ({ page, loginAs, api, a11y }) => {
	test.setTimeout(240_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const slot = await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	const empty = await createSlot(client, event, event.venue.a2, '10:00', '12:00', {
		proposable: true
	});
	await createSlot(client, event, event.venue.hall, '20:00', '22:00', {}, DAY1);
	const session = await createSession(client, slot, 'Séance');
	for (const path of [
		planning(event, 'list'),
		planning(event, 'grid'),
		planning(event, 'list', DAY2),
		eventUrl(event, `/schedule/slots/new?day=${DAY1}&location=${event.venue.a1}`),
		eventUrl(event, `/schedule/slots/${empty.id}?day=${DAY1}`),
		eventUrl(event, '/schedule/series'),
		eventUrl(event, `/schedule/sessions/${session.id}`),
		eventUrl(event, '/schedule/activities'),
		eventUrl(event, '/schedule/print')
	]) {
		await page.goto(path);
		await expect(title(page)).toBeVisible();
		await page.waitForLoadState('networkidle');
		await expectPageFits(page);
		await a11y.check();
	}
});
