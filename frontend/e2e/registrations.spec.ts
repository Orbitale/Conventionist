/** Inscriptions (FS INS-xx) contre le vrai backend, côté gestionnaire. */
import {
	createEvent,
	createSession,
	createSlot,
	DAY1,
	eventUrl,
	expect,
	expectPageFits,
	modalPrimary,
	test,
	title,
	toast,
	type BackendClient
} from './fixtures/events.ts';

// Parcours complets contre le vrai backend : 30 s ne suffisent pas sur une machine chargée.
test.describe.configure({ timeout: 90_000 });

async function seed(client: BackendClient) {
	const event = await createEvent(client, { published: true, open: true });
	const first = await createSession(
		client,
		await createSlot(client, event, event.venue.a1, '10:00', '12:00'),
		'Atelier peinture'
	);
	const second = await createSession(
		client,
		await createSlot(client, event, event.venue.a2, '10:00', '12:00'),
		'Tournoi'
	);
	return { event, first, second };
}

test('par séance : ouverture groupée, jauge, ajout, dépassement confirmé, pointage, annulation', async ({
	page,
	loginAs,
	api
}) => {
	await loginAs('admin', { real: true });
	const { event, first } = await seed(api.client());
	await page.goto(eventUrl(event, `/registrations?day=${DAY1}`));
	await expect(page.getByTestId('registration-session')).toHaveCount(2);
	await page.getByText('Sélectionner les 2 séances fermées').click();
	await page.getByTestId('open-selection').click();
	await expect(toast(page, 'Inscriptions ouvertes pour 2 séances')).toBeVisible();
	const line = page.getByTestId('registration-session').filter({ hasText: 'Tournoi' });
	await expect(line).toContainText('Ouvertes');
	await line.getByTestId('toggle-registrations').click();
	await expect(line).toContainText('Fermées');

	// Jauge à 2, réglée sur la page de la séance.
	await page.goto(eventUrl(event, `/schedule/sessions/${first.id}`));
	await page.getByLabel(/^Jauge/).fill('2');
	await page.getByTestId('form-submit').click();
	await expect(toast(page, 'Les réglages de la séance sont enregistrés')).toBeVisible();

	await page.goto(eventUrl(event, `/registrations/sessions/${first.id}`));
	const add = async (name: string, size: string) => {
		await page.getByLabel('Nom', { exact: true }).fill(name);
		await page.getByLabel('Nombre de personnes').fill(size);
		await page.getByRole('button', { name: 'Inscrire' }).click();
	};
	await add('Camille Martin', '2');
	const attendee = (name: string) => page.getByTestId('attendee').filter({ hasText: name });
	await expect(attendee('Camille Martin')).toContainText('2 personnes');
	await add('Sacha Petit', '1');
	await expect(page.locator('.bx--modal.is-visible')).toContainText('dépasse la jauge');
	await modalPrimary(page).click();
	await expect(attendee('Sacha Petit')).toBeVisible();

	await attendee('Camille Martin').getByTestId('check-in').click();
	await expect(page.getByTestId('attendance')).toContainText('2 arrivées');
	await attendee('Sacha Petit').getByTestId('registration-cancel').click();
	await modalPrimary(page).click();
	await expect(attendee('Sacha Petit')).toHaveCount(0);
	await expect(page.getByTestId('attendance')).toContainText('1 inscription, 2 personnes');

	// Jauge sous les places prises : refus expliqué.
	await page.goto(eventUrl(event, `/schedule/sessions/${first.id}`));
	await page.getByLabel(/^Jauge/).fill('1');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('form-error-summary')).toContainText('places déjà prises (2)');
});

test('par personne : tout annuler, bloquer, débloquer', async ({
	page,
	loginAs,
	accounts,
	api
}) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const { event, first } = await seed(client);
	await client.expect(200, 'POST', `/api/sessions/${first.id}/open-registrations`, {
		version: first.version
	});
	const published = (await client.expect(200, 'GET', `/api/events/${event.id}`)) as {
		version: number;
	};
	await client.expect(200, 'POST', `/api/events/${event.id}/publish-schedule`, {
		version: published.version
	});
	const attendee = await accounts.session(
		await accounts.create('participant', { displayName: 'Dominique Joueuse' })
	);
	await attendee.expect(201, 'POST', `/api/public/sessions/${first.id}/registrations`, {
		name: 'Dominique Joueuse',
		partySize: 2
	});

	await page.goto(eventUrl(event, '/registrations/people'));
	const person = page.getByRole('row').filter({ hasText: 'Dominique Joueuse' });
	await expect(person).toBeVisible();
	await page.getByTestId('person-block').click();
	await modalPrimary(page).click();
	await expect(page.getByTestId('registration-blocks')).toContainText('Dominique Joueuse');
	await page.getByTestId('person-cancel').click();
	await modalPrimary(page).click();
	await expect(toast(page, '1 inscription est annulée')).toBeVisible();
	const refused = await attendee.call('POST', `/api/public/sessions/${first.id}/registrations`, {
		name: 'Dominique Joueuse',
		partySize: 1
	});
	expect(refused.status).toBeGreaterThanOrEqual(400);
	await page.getByTestId('block-remove').click();
	await expect(page.getByText('Personne n’est bloqué.')).toBeVisible();
});

test('export CSV des inscriptions et du programme', async ({ page, loginAs, api }) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const { event, first } = await seed(client);
	await client.expect(201, 'POST', `/api/sessions/${first.id}/registrations`, {
		name: 'Camille Martin',
		partySize: 2
	});
	for (const [path, testid, text] of [
		['/registrations', 'registrations-export', 'Camille Martin'],
		['/schedule', 'schedule-export', 'Atelier peinture']
	] as const) {
		await page.goto(eventUrl(event, path));
		const [download] = await Promise.all([
			page.waitForEvent('download'),
			page.getByTestId(testid).click()
		]);
		expect(download.suggestedFilename()).toMatch(/\.csv$/);
		const { readFile } = await import('node:fs/promises');
		expect(await readFile(await download.path(), 'utf8')).toContain(text);
	}
});

test('accessibilité et largeur des écrans d’inscriptions', async ({ page, loginAs, api, a11y }) => {
	test.setTimeout(240_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const { event, first } = await seed(client);
	await client.expect(201, 'POST', `/api/sessions/${first.id}/registrations`, {
		name: 'Camille Martin',
		partySize: 2
	});
	for (const path of [
		'/registrations',
		`/registrations/sessions/${first.id}`,
		'/registrations/people',
		'/registrations/print'
	]) {
		await page.goto(eventUrl(event, path));
		await expect(title(page)).toBeVisible();
		await page.waitForLoadState('networkidle');
		await expectPageFits(page);
		await a11y.check();
	}
});
