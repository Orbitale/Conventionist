/** Évènements (FS EVT-xx) contre le vrai backend : création guidée, publication, réglages, droits. */
import {
	at,
	createEvent,
	createPublishedMap,
	createSession,
	createSlot,
	DAY1,
	DAY2,
	eventUrl,
	expect,
	expectPageFits,
	modalPrimary,
	REAL_PASSWORD,
	test,
	title,
	toast,
	waitForServiceWorker
} from './fixtures/events.ts';

// Parcours complets contre le vrai backend : 30 s ne suffisent pas sur une machine chargée.
test.describe.configure({ timeout: 90_000 });

test.describe('parcours du gestionnaire', () => {
	test('crée un évènement guidé, son programme, et publie séparément l’évènement puis le programme', async ({
		page,
		loginAs,
		api
	}) => {
		await loginAs('admin', { real: true });
		const { venue } = await createEvent(api.client());
		const name = `Convention ${Date.now().toString(36)}`;

		await page.goto('/fr/manage/events');
		await page.getByRole('button', { name: 'Créer un évènement' }).click();
		await page.getByLabel('Nom de l’évènement').fill(name);
		await page.getByLabel('Lieu', { exact: true }).selectOption({ label: `${venue.name} (Lyon)` });
		await page.getByRole('button', { name: 'Continuer' }).click();
		await expect(page.getByRole('heading', { name: 'Dates et ouvertures' })).toBeFocused();
		await page.getByLabel('Début').fill(`${DAY1}T09:00`);
		await page.getByLabel('Fin', { exact: true }).fill(`${DAY1}T08:00`);
		await page.getByRole('button', { name: 'Créer l’évènement' }).click();
		await expect(page.getByTestId('form-error-summary')).toContainText('après le début');
		await page.getByLabel('Fin', { exact: true }).fill(`${DAY2}T18:00`);
		await page.getByRole('button', { name: 'Créer l’évènement' }).click();
		await page.getByTestId('event-open').click();
		await expect(title(page)).toHaveText('Tableau de bord');
		await expect(page.getByTestId('event-bar')).toContainText('Brouillon');

		// La liste de contrôle nomme ce qui manque et mène à la correction.
		const description = page.getByTestId('check-description_set').first();
		await expect(description).toContainText('à faire');
		await description.getByRole('link').click();
		await expect(title(page)).toHaveText('Informations de l’évènement');
		await page.getByTestId('rich-description').click();
		await page.keyboard.type('Un week-end de jeux.');
		await page.getByTestId('form-submit').click();
		await expect(toast(page, 'est enregistré')).toBeVisible();

		await page.getByTestId('event-tabs').getByRole('link', { name: 'Programme' }).click();
		await page.getByTestId('slot-new').click();
		await page.getByLabel('Emplacement', { exact: true }).selectOption(venue.a1);
		await page.getByLabel('Début').fill(`${DAY1}T10:00`);
		await page.getByLabel('Fin', { exact: true }).fill(`${DAY1}T12:00`);
		await page.getByTestId('form-submit').click();
		await expect(toast(page, 'Le créneau est créé')).toBeVisible();

		// Même emplacement, heures qui se croisent : refusé, en nommant ce qui gêne.
		await page.getByTestId('event-tabs').getByRole('link', { name: 'Programme' }).click();
		await page.getByTestId('slot-new').click();
		await page.getByLabel('Emplacement', { exact: true }).selectOption(venue.hall);
		await page.getByLabel('Début').fill(`${DAY1}T11:00`);
		await page.getByLabel('Fin', { exact: true }).fill(`${DAY1}T13:00`);
		await expect(page.getByTestId('conflict-list')).toContainText('Ce qui gêne');
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('conflict-list')).toContainText('Refusé');
		await expect(page.getByTestId('conflict-list')).toContainText(
			'Stand A1, sam. 12 juin 10:00–12:00'
		);

		// Placer une activité de l'organisation sur le créneau.
		await page.goto(page.url().replace(/\/schedule.*/, `/schedule?day=${DAY1}&view=list`));
		await page.getByRole('link', { name: /Créneau vide : placer une activité/ }).click();
		await page.getByText('D’une nouvelle activité de l’organisation').click();
		await page.getByLabel('Nom de l’activité').fill('Tournoi d’ouverture');
		await page.getByRole('button', { name: 'Créer et placer l’activité' }).click();
		await expect(toast(page, 'L’activité est placée')).toBeVisible();

		await page.getByTestId('event-tabs').getByRole('link', { name: 'Tableau de bord' }).click();
		await page.getByTestId('event-publish').click();
		await expect(toast(page, 'est en ligne')).toBeVisible();
		await expect(page.getByTestId('event-bar')).toContainText('Programme non publié');
		await page.getByTestId('schedule-publish').click();
		await expect(page.getByTestId('event-bar')).toContainText('Programme en ligne');

		// Le public les voit réellement.
		const href = await page
			.getByRole('link', { name: 'Voir la page publique' })
			.getAttribute('href');
		const slug = String(href).split('/').at(-1);
		const publicEvent = await fetch(`${process.env.API_URL}/api/public/events/${slug}`).then(
			(response) => response.json() as Promise<{ name: string; schedulePublished: boolean }>
		);
		expect(publicEvent).toMatchObject({ name, schedulePublished: true });
	});

	test('dépublier avec des inscriptions demande confirmation et annonce combien', async ({
		page,
		loginAs,
		api
	}) => {
		await loginAs('admin', { real: true });
		const client = api.client();
		const event = await createEvent(client, { published: true, open: true });
		const session = await createSession(
			client,
			await createSlot(client, event, event.venue.a1, '10:00', '12:00'),
			'Séance'
		);
		await client.expect(201, 'POST', `/api/sessions/${session.id}/registrations`, {
			name: 'Camille',
			partySize: 1
		});
		await page.goto(eventUrl(event, '/settings/publication'));
		await page.getByTestId('event-unpublish').click();
		await modalPrimary(page).click();
		await expect(page.locator('.bx--modal.is-visible')).toContainText('1 inscription');
		await modalPrimary(page).click();
		await expect(page.getByTestId('event-bar')).toContainText('Brouillon');
	});

	test('déplacer les dates : créneaux hors limites nommés, puis changement accepté', async ({
		page,
		loginAs,
		api
	}) => {
		await loginAs('admin', { real: true });
		const client = api.client();
		const event = await createEvent(client);
		await createSlot(client, event, event.venue.a1, '10:00', '12:00');
		await page.goto(eventUrl(event, '/settings/dates'));
		await page.getByLabel('Début').fill(`${DAY2}T09:00`);
		await page.getByRole('button', { name: 'Vérifier les nouvelles dates' }).click();
		await expect(page.getByTestId('conflict-list')).toContainText('1 créneau sortirait');
		await expect(page.getByTestId('conflict-list')).toContainText('Stand A1');

		await page.getByLabel('Début').fill(`${DAY1}T08:00`);
		await page.getByRole('button', { name: 'Vérifier les nouvelles dates' }).click();
		await modalPrimary(page).click();
		await expect(toast(page, 'Les dates sont changées')).toBeVisible();
		await expect(page.getByTestId('event-bar')).toContainText('08:00');

		// Changer de lieu est refusé tant qu'un créneau désigne un emplacement, et le dit.
		const other = await createEvent(client);
		await page.reload();
		await page.getByLabel('Lieu', { exact: true }).selectOption(other.venue.id);
		await page.getByRole('button', { name: 'Changer de lieu' }).click();
		await expect(page.getByTestId('form-error-summary')).toContainText('1 créneau du programme');
	});

	test('gestionnaires : invitation, révocation, retrait avec ré-authentification', async ({
		page,
		loginAs,
		api
	}) => {
		await loginAs('admin', { real: true });
		const event = await createEvent(api.client());
		await page.goto(eventUrl(event, '/settings/managers'));
		const email = `invite-${Date.now().toString(36)}@e2e.invalid`;
		await page.getByLabel('Adresse e-mail').fill(email);
		await page.getByRole('button', { name: 'Envoyer l’invitation' }).click();
		await expect(page.getByTestId('invitation')).toContainText(email);
		await page.getByTestId('invitation-revoke').click();
		await expect(page.getByRole('dialog')).toContainText(email);
		await modalPrimary(page).click();
		await expect(page.getByTestId('invitation')).toHaveCount(0);

		// Se retirer soi-même : confirmation, mot de passe, puis refus « dernier gestionnaire ».
		await page.getByTestId('member-remove').click();
		await modalPrimary(page).click();
		const password = page.locator('.bx--modal.is-visible input[type="password"]');
		await expect(password.or(toast(page, 'au moins un gestionnaire'))).toBeVisible();
		if (await password.isVisible()) {
			await password.fill(REAL_PASSWORD);
			await modalPrimary(page).click();
		}
		await expect(toast(page, 'au moins un gestionnaire')).toBeVisible();
		await expect(page.getByTestId('member')).toHaveCount(1);
	});

	test('gestionnaire d’évènement sans le lieu : voit, imprime et exporte les plans d’un brouillon', async ({
		page,
		loginAs,
		accounts
	}) => {
		const owner = await accounts.session(await accounts.create('admin'));
		const event = await createEvent(owner);
		const map = await createPublishedMap(owner, event.venue);
		const account = await loginAs('participant', { real: true });
		await owner.expect(202, 'POST', '/api/invitations', {
			type: 'event_manager',
			targetId: event.id,
			email: account.email
		});
		await page.goto('/fr/account/invitations');
		await page.getByRole('button', { name: /Accepter/ }).click();
		await expect(page.getByRole('button', { name: /Accepter/ })).toHaveCount(0);

		await page.goto(eventUrl(event, `/settings/maps?map=${map.id}`));
		const preview = page.getByTestId('maps-preview');
		await expect(preview.getByTestId('map-legend')).toContainText('Stand A1');
		await expect(preview.getByRole('button', { name: /Imprimer/ })).toBeVisible();
		const download = page.waitForEvent('download');
		await preview.getByRole('button', { name: /PNG/ }).click();
		expect((await download).suggestedFilename()).toMatch(/\.png$/);
		await expectPageFits(page);
	});

	test('tableau de bord : un créneau en manque se règle en un lien', async ({
		page,
		loginAs,
		api
	}) => {
		await loginAs('admin', { real: true });
		const client = api.client();
		const event = await createEvent(client);
		const role = (await client.expect(201, 'POST', `/api/events/${event.id}/volunteer-posts`, {
			name: 'Buvette',
			public: false
		})) as { id: string };
		const shift = (await client.expect(201, 'POST', `/api/volunteer-posts/${role.id}/shifts`, {
			startsAt: at(DAY1, '10:00'),
			endsAt: at(DAY1, '12:00'),
			minVolunteers: 1,
			maxVolunteers: null,
			selfService: false
		})) as { id: string };
		await page.goto(eventUrl(event));
		await page.getByRole('link', { name: /Ouvrir « Buvette/ }).click();
		await expect(page).toHaveURL(new RegExp(`/volunteers/shifts/${shift.id}$`));
	});

	test('archiver rend l’évènement non modifiable, désarchiver le rend de nouveau', async ({
		page,
		loginAs,
		api
	}) => {
		await loginAs('admin', { real: true });
		const event = await createEvent(api.client());
		// L'aperçu, au-dessus du bouton, le déplace en s'affichant : un clic à cet instant se perdrait.
		const settled = () => expect(page.getByTestId('event-preview')).toBeVisible();
		await page.goto(eventUrl(event, '/settings/publication'));
		await settled();
		await page.getByTestId('event-archive').click();
		await modalPrimary(page).click();
		await expect(page.getByTestId('event-archived')).toBeVisible();
		await page.getByTestId('section-nav').getByRole('link', { name: 'Informations' }).click();
		await expect(page.getByLabel('Nom de l’évènement')).toBeDisabled();
		await page.getByTestId('section-nav').getByRole('link', { name: 'Publication' }).click();
		await settled();
		await page.getByTestId('event-unarchive').click();
		await modalPrimary(page).click();
		await expect(page.getByTestId('event-archived')).toHaveCount(0);

		await page.getByTestId('section-nav').getByRole('link', { name: 'Journal' }).click();
		await expect(page.getByTestId('event-journal')).toContainText('Évènement archivé');
		await expect(page.getByTestId('event-journal')).toContainText('Évènement désarchivé');
	});
});

test.describe('droits', () => {
	test('le gestionnaire d’un autre évènement et un participant sont refusés', async ({
		page,
		loginAs,
		accounts
	}) => {
		const owner = await accounts.session(await accounts.create('admin'));
		const event = await createEvent(owner);

		await loginAs('participant', { real: true });
		await page.goto(eventUrl(event));
		await expect(page.getByTestId('event-tabs')).toHaveCount(0);
		await expect(page.getByTestId('access-denied')).toBeVisible();
	});

	test('un gestionnaire d’un autre évènement ne lit ni le programme ni les inscrits', async ({
		page,
		loginAs,
		accounts,
		api
	}) => {
		const owner = await accounts.session(await accounts.create('admin'));
		const event = await createEvent(owner);
		await loginAs('admin', { real: true });
		const mine = await createEvent(api.client());
		await page.goto(eventUrl(mine));
		await expect(page.getByTestId('event-tabs')).toBeVisible();
		for (const path of ['', '/schedule', '/registrations', '/settings/managers']) {
			await page.goto(eventUrl(event, path));
			await expect(
				page.getByText('Cet élément est introuvable').or(page.getByTestId('access-denied'))
			).toBeVisible();
			await expect(page.getByTestId('event-tabs')).toHaveCount(0);
		}
		const reply = await api.client().call('GET', `/api/events/${event.id}`);
		expect([403, 404]).toContain(reply.status);
	});
});

test('hors ligne : programme lisible en cache, écritures désactivées', async ({
	page,
	loginAs,
	api,
	network,
	browserName
}) => {
	test.skip(browserName === 'webkit', 'Hors ligne vérifié sur Chromium et Firefox');
	await loginAs('superAdmin', { real: true, personalDevice: true, returnTo: '/fr/manage/events' });
	const client = api.client();
	const event = await createEvent(client);
	const slot = await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	await createSession(client, slot, 'Partie du matin');
	const url = eventUrl(event, `/schedule?day=${DAY1}&view=list`);
	await page.goto(url);
	await expect(page.getByTestId('schedule-list')).toContainText('Partie du matin');
	await waitForServiceWorker(page);

	// Au retour du réseau, tous les jours de l'évènement géré sont préchargés (HL-05).
	await network.goOffline();
	await network.goOnline();
	await expect
		.poll(() =>
			api.requests.some(({ path }) => path.includes(`/${event.id}/time-slots?day=${DAY2}`))
		)
		.toBe(true);
	await expect(page.locator('html')).toHaveAttribute('data-preload', 'done');

	await network.goOffline();
	await expect(page.getByTestId('slot-new')).toBeDisabled();
	await page.reload();
	await expect(page.getByTestId('schedule-list')).toContainText('Partie du matin');
	await expect(page.getByTestId('offline-banner')).toBeVisible();
	await expect(page.getByTestId('slot-new')).toBeDisabled();
	expect(api.offlineWrites()).toEqual([]);

	// Pages jamais ouvertes en ligne, lisibles grâce au préchargement.
	await page.goto(eventUrl(event, `/schedule?day=${DAY2}&view=list`));
	await expect(page.getByText('Aucun créneau ce jour-là.')).toBeVisible();
	await page.goto(eventUrl(event, `/registrations?day=${DAY1}`));
	await expect(page.getByTestId('registration-session')).toContainText('Partie du matin');
});

test('accessibilité et largeur : liste, création, tableau de bord et réglages', async ({
	page,
	loginAs,
	api,
	a11y
}) => {
	test.setTimeout(240_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client, { published: true, open: true });
	await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	for (const path of [
		'/fr/manage/events',
		'/fr/manage/events/new',
		eventUrl(event),
		...['', '/openings', '/dates', '/maps', '/managers', '/publication', '/journal'].map((page_) =>
			eventUrl(event, `/settings${page_}`)
		)
	]) {
		await page.goto(path);
		await expect(title(page)).toBeVisible();
		await page.waitForLoadState('networkidle');
		await expectPageFits(page);
		await a11y.check();
	}
});
