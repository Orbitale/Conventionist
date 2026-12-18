/**
 * Bénévolat, écrans de gestion (FS BENO-01 à BENO-12), contre le vrai backend : chaque test crée son
 * évènement par l'API et vérifie le résultat à l'écran, puis dans l'API quand cela compte.
 */
import type { Page } from '@playwright/test';
import {
	at,
	createEvent,
	createSession,
	createSlot,
	DAY1,
	DAY2,
	expect,
	modalPrimary,
	test,
	title,
	toast,
	type SeededEvent
} from './fixtures/events.ts';
import {
	expectNoHorizontalScroll,
	waitForServiceWorker,
	type BackendClient
} from './fixtures/index.ts';

/** Captures pour la relecture visuelle, si `SHOTS_DIR` est donné. */
const DIR = process.env.SHOTS_DIR ?? '';

type Ref = { id: string; version: number };
type List<T> = { member: T[] };

const url = (event: SeededEvent, path = '') => `/fr/manage/events/${event.id}/volunteers${path}`;
const post = async (client: BackendClient, path: string, body: object, status = 201) =>
	(await client.expect(status, 'POST', path, body)) as Ref;
const list = async <T>(client: BackendClient, path: string) =>
	((await client.expect(200, 'GET', path)) as List<T>).member;

const addTeam = (client: BackendClient, event: SeededEvent, name: string) =>
	post(client, `/api/events/${event.id}/volunteer-teams`, { name, color: '#0f62fe' });
const addPost = (client: BackendClient, event: SeededEvent, name: string, extra: object = {}) =>
	post(client, `/api/events/${event.id}/volunteer-posts`, { name, public: true, ...extra });
const addShift = (
	client: BackendClient,
	role: Ref,
	from: string,
	to: string,
	extra: object = {},
	day = DAY1
) =>
	post(client, `/api/volunteer-posts/${role.id}/shifts`, {
		startsAt: at(day, from),
		endsAt: at(day, to),
		minVolunteers: 1,
		maxVolunteers: null,
		selfService: false,
		...extra
	});
const addPerson = (client: BackendClient, event: SeededEvent, name: string, extra: object = {}) =>
	post(client, `/api/events/${event.id}/volunteers`, { name, ...extra });
const assign = (client: BackendClient, shift: Ref, person: Ref) =>
	post(client, `/api/volunteer-shifts/${shift.id}/assignments`, { volunteerId: person.id });

async function openApplications(client: BackendClient, event: SeededEvent) {
	const { version } = (await client.expect(200, 'GET', `/api/events/${event.id}`)) as Ref;
	await client.expect(200, 'PUT', `/api/events/${event.id}/settings`, {
		proposalsOpen: false,
		registrationsOpen: false,
		volunteerApplicationsOpen: true,
		hostsManageRegistrations: false,
		accountRequiredForRegistration: false,
		version
	});
}
const apply = (client: BackendClient, event: SeededEvent, name: string, extra: object = {}) =>
	client.expect(201, 'POST', `/api/public/events/${event.slug}/volunteers`, { name, ...extra });

const row = (page: Page, testid: string, text: string) =>
	page.getByTestId(testid).filter({ hasText: text });

/** Ouvre une page et attend ses données : le premier appel d'un backend à froid est lent. */
async function visit(page: Page, path: string) {
	// `a11y.check` laisse le pointeur sur le bouton de thème, dont l'infobulle élargit la page.
	await page.mouse.move(260, 400);
	await page.goto(path);
	await expect(title(page)).toBeVisible({ timeout: 20_000 });
	await expect(page.getByRole('main').getByText('Chargement…')).toHaveCount(0, { timeout: 20_000 });
}

test('poste, créneau, candidature, affectation : la couverture est atteinte', async ({
	page,
	loginAs,
	accounts,
	api
}) => {
	test.setTimeout(90_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client, { published: true });

	// Le poste, dans un endroit absent du plan.
	await visit(page, url(event));
	await page.getByRole('link', { name: 'Créer les équipes et les postes' }).click();
	await page.getByTestId('applications-toggle').click();
	await expect(page.getByTestId('applications-setting')).toContainText('ouvert');
	await page.getByRole('button', { name: 'Nouveau poste' }).click();
	await page.getByLabel('Nom du poste').fill('Buvette');
	// Interne par défaut (BENO-02) : le publier est un choix.
	await expect(page.locator('input[name="public"]')).not.toBeChecked();
	await page.getByText('Un autre endroit').click();
	await page.getByLabel('Endroit', { exact: true }).fill('Cour');
	await page.getByRole('button', { name: 'Créer le poste' }).click();
	await expect(title(page)).toHaveText('Buvette');

	// Son créneau : 9 h – 12 h le premier jour, par défaut.
	await page.getByRole('button', { name: 'Nouveau créneau' }).click();
	await page.getByRole('button', { name: 'Créer le créneau' }).click();
	await expect(page.getByTestId('staffing').first()).toHaveAttribute(
		'data-coverage',
		'understaffed'
	);
	const shiftUrl = page.url();

	const applicant = await accounts.session(await accounts.create('participant'));
	await apply(applicant, event, 'Lou Garnier');

	await visit(page, url(event));
	await expect(page.getByTestId('coverage-verdict')).toContainText('1 place à pourvoir');
	await page.getByTestId('attention').getByRole('link', { name: '1 candidature' }).click();
	await row(page, 'application', 'Lou Garnier').getByTestId('person-accept').click();
	await expect(toast(page, 'Candidature de Lou Garnier acceptée')).toBeVisible();
	await expect(page.getByTestId('application')).toHaveCount(0);

	// De la couverture au créneau en manque, en un lien.
	await visit(page, url(event));
	await page.getByTestId('coverage-gaps').getByRole('link', { name: 'Affecter' }).click();
	await expect(page).toHaveURL(new RegExp(new URL(shiftUrl).pathname));
	await row(page, 'candidate', 'Lou Garnier').getByTestId('assign').click();
	await expect(row(page, 'assignment', 'Lou Garnier')).toBeVisible();

	await visit(page, url(event));
	await expect(page.getByTestId('coverage-verdict')).toContainText('Il y a assez de bénévoles');
});

test('série : aperçu, puis création ; autour d’une séance', async ({ page, loginAs, api }) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const role = await addPost(client, event, 'Accueil');
	const slot = await createSlot(client, event, event.venue.a1, '14:00', '16:00');
	const session = await createSession(client, slot, 'Atelier peinture');

	await visit(page, url(event, `/shifts/new?mode=series&post=${role.id}&day=${DAY2}`));
	await page.getByRole('button', { name: 'Voir l’aperçu' }).click();
	await expect(page.getByTestId('series-preview')).toContainText('4 créneaux seront créés');
	expect(await list(client, `/api/events/${event.id}/volunteer-shifts`)).toHaveLength(0);
	await page.getByRole('button', { name: 'Créer 4 créneaux' }).click();
	await expect(title(page)).toHaveText('Planning bénévole');
	expect(await list(client, `/api/events/${event.id}/volunteer-shifts`)).toHaveLength(4);

	await visit(page, url(event, `/shifts/new?mode=session&post=${role.id}&session=${session.id}`));
	await expect(page.getByText('13:45–16:15')).toBeVisible();
	await page.getByRole('button', { name: 'Créer le créneau' }).click();
	await expect(page.getByText('Atelier peinture')).toBeVisible();
});

test('plage proposée : acceptée telle quelle, puis une autre déclinée', async ({
	page,
	loginAs,
	accounts,
	api
}) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client, { published: true });
	const role = await addPost(client, event, 'Buvette');
	await openApplications(client, event);
	const applicant = await accounts.session(await accounts.create('participant'));
	const wish = (from: string, to: string) => ({
		postId: role.id,
		startsAt: at(DAY1, from),
		endsAt: at(DAY1, to)
	});
	await apply(applicant, event, 'Noa Lefèvre', {
		wishes: [wish('10:00', '12:30'), wish('15:00', '17:00')]
	});

	// Tant que la candidature n'est pas acceptée, l'API refuse d'affecter : le refus est expliqué.
	await visit(page, url(event, '/wishes'));
	await row(page, 'wish', '10:00–12:30').getByTestId('wish-accept').click();
	await expect(toast(page, 'traitez d’abord sa candidature')).toBeVisible();

	await page.getByRole('link', { name: 'Noa Lefèvre' }).first().click();
	await expect(page.getByTestId('wish-accept')).toHaveCount(0);
	await page.getByTestId('person-accept').click();
	await row(page, 'wish', '10:00–12:30').getByTestId('wish-accept').click();
	await expect(page.getByTestId('person-assignments')).toContainText('10:00–12:30');
	await expect(page.getByTestId('person-hours')).toContainText('2,5 h prévues');

	await row(page, 'wish', '15:00–17:00').getByTestId('wish-decline').click();
	await page.getByLabel('Message (facultatif)').fill('Déjà complet à ces heures.');
	await modalPrimary(page).click();
	await expect(page.getByTestId('wish')).toHaveCount(0);

	const shifts = await list<{ startsAt: string; filled: number }>(
		client,
		`/api/events/${event.id}/volunteer-shifts`
	);
	expect(shifts).toHaveLength(1);
	expect(shifts[0]?.filled).toBe(1);
});

test('conflits : expliqués avant et après l’essai', async ({ page, loginAs, accounts, api }) => {
	test.setTimeout(60_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client, { published: true });
	const role = await addPost(client, event, 'Accueil');
	const morning = await addShift(client, role, '10:00', '12:00');
	const overlap = await addShift(client, role, '11:00', '13:00');
	const alix = await addPerson(client, event, 'Alix Moreau');

	await test.step('la page est ouverte, la personne est prise ailleurs entre-temps', async () => {
		await visit(page, url(event, `/shifts/${overlap.id}`));
		await expect(row(page, 'candidate', 'Alix Moreau').getByTestId('assign')).toBeVisible();
		await assign(client, morning, alix);
		await row(page, 'candidate', 'Alix Moreau').getByTestId('assign').click();
		await expect(toast(page, 'deux endroits en même temps')).toContainText('Accueil 10:00–12:00');
		await page.reload();
		await expect(row(page, 'candidate', 'Alix Moreau')).toContainText(
			'Déjà pris : Accueil 10:00–12:00'
		);
		await expect(row(page, 'candidate', 'Alix Moreau').getByTestId('assign')).toHaveCount(0);
	});

	await test.step('hors disponibilités : possible après confirmation', async () => {
		await openApplications(client, event);
		const applicant = await accounts.session(await accounts.create('participant'));
		await apply(applicant, event, 'Sacha Petit', {
			availabilities: [{ startsAt: at(DAY2, '10:00'), endsAt: at(DAY2, '18:00') }]
		});
		const [sacha] = await list<Ref>(client, `/api/events/${event.id}/volunteers?status=pending`);
		await post(client, `/api/volunteers/${sacha?.id}/accept`, { version: sacha?.version }, 200);
		await page.reload();
		const candidate = row(page, 'candidate', 'Sacha Petit');
		await expect(candidate).toContainText('Hors de ses disponibilités');
		await candidate.getByTestId('assign').click();
		await modalPrimary(page).click();
		await expect(row(page, 'assignment', 'Sacha Petit')).toBeVisible();
	});

	await test.step('refuser une personne affectée : les créneaux perdus sont nommés', async () => {
		await visit(page, url(event, `/people/${alix.id}`));
		await page.getByTestId('person-decline').click();
		await modalPrimary(page).click();
		await expect(page.getByTestId('modal-error')).toContainText('Accueil 10:00–12:00');
		await modalPrimary(page).click();
		await expect(page.getByTestId('status').first()).toHaveAttribute('data-status', 'declined');
	});
});

test('jour J : arrivée, départ, absence, annulation', async ({ page, loginAs, api }) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const role = await addPost(client, event, 'Accueil');
	const shift = await addShift(client, role, '10:00', '12:00');
	for (const name of ['Alix Moreau', 'Sacha Petit']) {
		await assign(client, shift, await addPerson(client, event, name));
	}
	await visit(page, url(event, `/today?day=${DAY1}`));
	const [alix, sacha] = [
		row(page, 'attendance-row', 'Alix Moreau'),
		row(page, 'attendance-row', 'Sacha Petit')
	];
	const button = await alix.getByTestId('attendance-checkIn').boundingBox();
	expect(button?.height).toBeGreaterThanOrEqual(44);
	await alix.getByTestId('attendance-checkIn').click();
	await expect(alix).toContainText('Sur place depuis');
	await alix.getByTestId('attendance-checkOut').click();
	await expect(alix.getByTestId('status')).toHaveAttribute('data-status', 'done');
	await sacha.getByTestId('attendance-absent').click();
	await expect(sacha.getByTestId('status')).toHaveAttribute('data-status', 'absent');
	await sacha.getByTestId('attendance-reset').click();
	await expect(sacha.getByTestId('attendance-checkIn')).toBeVisible();
});

test('responsable d’équipe : son équipe, sans les coordonnées des autres', async ({
	page,
	loginAs,
	accounts,
	api
}, info) => {
	test.setTimeout(60_000);
	const manager = await accounts.session(await accounts.create('admin'));
	const event = await createEvent(manager, { published: true });
	const [bar, door] = [
		await addTeam(manager, event, 'Buvette'),
		await addTeam(manager, event, 'Accueil')
	];
	const barShift = await addShift(
		manager,
		await addPost(manager, event, 'Service', { teamId: bar.id }),
		'10:00',
		'12:00'
	);
	const doorShift = await addShift(
		manager,
		await addPost(manager, event, 'Vestiaire', { teamId: door.id }),
		'10:00',
		'12:00'
	);
	const alix = await assign(
		manager,
		barShift,
		await addPerson(manager, event, 'Alix', { phone: '0612345678' })
	);
	await assign(
		manager,
		doorShift,
		await addPerson(manager, event, 'Sacha', { phone: '0687654321' })
	);

	const morning = await createSlot(manager, event, event.venue.a1, '10:00', '12:00');
	await createSession(manager, morning, 'Tournoi de Go');
	const evening = await createSlot(manager, event, event.venue.a1, '14:00', '16:00');
	const hidden = await createSession(manager, evening, 'Séance masquée');
	await manager.expect(200, 'PUT', `/api/sessions/${hidden.id}/settings`, {
		visible: false,
		access: 'free',
		capacity: null,
		registrationsOpen: false,
		maxGroupSize: 6,
		version: hidden.version
	});

	const lead = await loginAs('participant', { real: true });
	await manager.expect(202, 'POST', '/api/invitations', {
		type: 'team_lead',
		targetId: bar.id,
		email: lead.email
	});
	const client = api.client();
	const [invitation] = await list<Ref>(client, '/api/me/invitations');
	const accepted = await client.call('POST', `/api/me/invitations/${invitation?.id}/accept`, {});
	expect(accepted.status).toBeLessThan(300);

	await visit(page, url(event, '/teams'));
	await expect(page.getByTestId('team')).toHaveCount(1);
	await expect(page.getByTestId('team')).toContainText('Buvette');
	await expect(page.getByTestId('applications-setting')).toHaveCount(0);

	await visit(page, url(event, '/people'));
	await expect(row(page, 'lead-person', 'Sacha')).toBeVisible();
	// BENO-09 : les coordonnées ne s'ouvrent qu'après un pointage dans son équipe (ou un souhait).
	await expect(page.getByTestId('contact-show')).toHaveCount(0);
	const checkIn = await client.call('POST', `/api/shift-assignments/${alix.id}/check-in`, {});
	expect(checkIn.status).toBe(200);
	await visit(page, url(event, '/people'));
	await expect(row(page, 'lead-person', 'Sacha').getByTestId('contact-show')).toHaveCount(0);
	await row(page, 'lead-person', 'Alix').getByTestId('contact-show').click();
	await expect(row(page, 'lead-person', 'Alix').getByRole('link')).toContainText('612345678');
	await expect(page.getByText('687654321')).toHaveCount(0);

	await visit(page, url(event, `/shifts/${doorShift.id}`));
	await expect(page.getByTestId('not-found')).toBeVisible();

	// Il retrouve son évènement, puis crée un poste SITUÉ et un créneau LIÉ à une séance (BENO-01, 03).
	await visit(page, '/fr/manage');
	if (DIR)
		await page.screenshot({ path: `${DIR}/${info.project.name}-equipe.png`, fullPage: true });
	await page.getByTestId('home-teams').getByTestId('team-card').click();
	await expect(title(page)).toHaveText('Couverture');
	await expect(page.getByTestId('event-switcher').getByRole('combobox')).toHaveValue(event.id);
	await visit(page, url(event, `/posts/new?team=${bar.id}`));
	await page.getByLabel('Nom du poste').fill('Renfort');
	await page.getByText('Un étage, une salle ou un stand du lieu').click();
	await page.locator('select[name="locationId"]').selectOption({ value: event.venue.a1 });
	await page.getByRole('button', { name: 'Créer le poste' }).click();
	await expect(title(page)).toHaveText('Renfort');
	await visit(page, url(event, '/shifts/new?mode=session'));
	const linkable = page.locator('select[name="sessionId"]');
	await expect(linkable.locator('option', { hasText: 'Tournoi de Go' })).toHaveCount(1);
	await expect(linkable.locator('option', { hasText: 'Séance masquée' })).toHaveCount(0);

	await page.goto(url(event, '/exports'));
	await expect(page.getByTestId('access-denied')).toBeVisible({ timeout: 20_000 });
	// Un seul titre de page : celui du refus (A11Y-02).
	await expect(page.locator('h1')).toHaveCount(1);
	for (const path of ['volunteers', 'exports/volunteers', 'badge-types']) {
		const { status } = await client.call('GET', `/api/events/${event.id}/${path}`);
		expect([403, 404]).toContain(status);
	}
});

test('accepter avec un message : la personne le lit dans son espace', async ({
	page,
	loginAs,
	accounts,
	api
}) => {
	const account = await accounts.create('participant');
	const applicant = await accounts.session(account);
	await loginAs('admin', { real: true });
	const event = await createEvent(api.client(), { published: true });
	await openApplications(api.client(), event);
	await apply(applicant, event, 'Lou Garnier');

	await visit(page, url(event, '/people'));
	await page.getByTestId('person-accept-message').click();
	const modal = page.getByTestId('decision-modal');
	await expect(modal).toContainText('Accepter Lou Garnier');
	await modal.getByRole('textbox').fill('Rendez-vous samedi à 9 h à l’accueil.');
	await modalPrimary(page).click();
	await expect(toast(page, 'Candidature de Lou Garnier acceptée.')).toBeVisible();
	const [mine] = await list<{ status: string; decisionMessage: string }>(
		applicant,
		'/api/me/volunteering'
	);
	expect(mine).toMatchObject({
		status: 'accepted',
		decisionMessage: 'Rendez-vous samedi à 9 h à l’accueil.'
	});
});

test('gestionnaire d’un autre évènement : rien à voir', async ({
	page,
	loginAs,
	accounts,
	api
}) => {
	const owner = await accounts.session(await accounts.create('admin'));
	const event = await createEvent(owner);
	const role = await addPost(owner, event, 'Poste secret');
	await loginAs('admin', { real: true });
	await createEvent(api.client());
	await page.goto(url(event));
	await expect(
		page.getByText('Accès refusé').or(page.getByText('introuvable')).first()
	).toBeVisible({
		timeout: 20_000
	});
	await expect(page.getByText('Poste secret')).toHaveCount(0);
	await expect(page.getByTestId('volunteers-nav')).toHaveCount(0);
	const { status } = await api.client().call('POST', `/api/volunteer-posts/${role.id}/shifts`, {
		startsAt: at(DAY1, '10:00'),
		endsAt: at(DAY1, '11:00'),
		minVolunteers: 1,
		selfService: false
	});
	expect([403, 404]).toContain(status);
});

test('clavier seul : de la liste du planning à l’affectation', async ({ page, loginAs, api }) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const role = await addPost(client, event, 'Accueil');
	await addShift(client, role, '10:00', '12:00');
	await addPerson(client, event, 'Alix Moreau');
	await visit(page, url(event, `/planning?day=${DAY1}&view=timeline`));
	await expect(page.getByTestId('shift-bar')).toBeVisible();
	await page.getByTestId('planning-view').getByRole('button', { name: 'Liste' }).focus();
	await page.keyboard.press('Enter');
	const link = page.getByTestId('shift-row').getByRole('link');
	await expect(link).toContainText('10:00–12:00');
	await link.focus();
	await page.keyboard.press('Enter');
	const button = page.getByTestId('candidate').getByTestId('assign');
	await expect(button).toBeVisible();
	await button.focus();
	await page.keyboard.press('Enter');
	await expect(row(page, 'assignment', 'Alix Moreau')).toBeVisible();
});

test('hors ligne : planning lisible, écritures désactivées', async ({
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
	const role = await addPost(client, event, 'Accueil');
	const shift = await addShift(client, role, '10:00', '12:00');
	await assign(client, shift, await addPerson(client, event, 'Alix Moreau'));
	await visit(page, url(event, `/today?day=${DAY1}`));
	await expect(page.getByTestId('attendance-checkIn')).toBeEnabled();
	await waitForServiceWorker(page);

	await network.goOffline();
	await expect(page.getByTestId('attendance-checkIn')).toBeDisabled();
	await page.reload();
	await expect(row(page, 'attendance-row', 'Alix Moreau')).toBeVisible();
	await expect(page.getByTestId('attendance-checkIn')).toBeDisabled();
	expect(api.offlineWrites()).toEqual([]);
});

test('exports : fichier CSV et feuilles à imprimer', async ({ page, loginAs, api }) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const role = await addPost(client, event, 'Accueil');
	const shift = await addShift(client, role, '10:00', '12:00');
	await assign(client, shift, await addPerson(client, event, 'Alix Moreau'));
	await visit(page, url(event, '/exports'));
	await expect(page.getByTestId('sheets')).toContainText('Alix Moreau');
	const download = page.waitForEvent('download');
	await page.getByTestId('export-people').click();
	expect((await download).suggestedFilename()).toMatch(/-benevoles\.csv$/);
});

test('feuilles d’émargement : par jour et par poste, gardés dans l’adresse', async ({
	page,
	loginAs,
	api
}) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	const alix = await addPerson(client, event, 'Alix Moreau');
	const sacha = await addPerson(client, event, 'Sacha Petit');
	const desk = await addPost(client, event, 'Accueil');
	const bar = await addPost(client, event, 'Buvette');
	await assign(client, await addShift(client, desk, '10:00', '12:00'), alix);
	await assign(client, await addShift(client, bar, '14:00', '16:00'), sacha);
	await assign(client, await addShift(client, bar, '10:00', '12:00', {}, DAY2), alix);

	await visit(page, url(event, '/exports'));
	const sheets = page.getByTestId('sheets').locator('table');
	await expect(sheets).toHaveCount(3);
	await page.getByLabel('Poste', { exact: true }).selectOption({ label: 'Buvette' });
	await expect(sheets).toHaveCount(2);
	await page.goto(`${page.url()}&day=${DAY2}`);
	await expect(sheets).toHaveCount(1);
	await expect(page.getByTestId('sheets')).toContainText('Alix Moreau');
	await expect(page.getByTestId('sheets')).not.toContainText('Sacha Petit');
	await page.getByLabel('Poste', { exact: true }).selectOption({ label: 'Accueil' });
	await expect(page.getByText('Aucune affectation ce jour-là sur ce poste.')).toBeVisible();
});

const AUDITED: [string, (id: Record<'role' | 'shift' | 'alix' | 'team', string>) => string[]][] = [
	[
		'couverture et planning',
		(id) => [
			'',
			`?day=${DAY1}&by=place`,
			`/planning?day=${DAY1}&view=timeline`,
			`/planning?day=${DAY1}&view=list`,
			`/shifts/new?mode=series&post=${id.role}`,
			`/shifts/${id.shift}`
		]
	],
	[
		'créneau, jour J et candidatures',
		(id) => [
			`/shifts/${id.shift}/edit`,
			`/today?day=${DAY1}`,
			'/people',
			'/people?status=accepted',
			'/people/new',
			`/people/${id.alix}`
		]
	],
	[
		'souhaits, équipes et exports',
		(id) => ['/wishes', '/teams', `/teams/${id.team}`, `/posts/${id.role}`, '/requests', '/exports']
	]
];
for (const [name, paths] of AUDITED) {
	test(`accessibilité et largeur : ${name}`, async ({ page, loginAs, accounts, api, a11y }) => {
		test.setTimeout(240_000);
		await loginAs('admin', { real: true });
		const client = api.client();
		const event = await createEvent(client, { published: true });
		const team = await addTeam(client, event, 'Accueil');
		const role = await addPost(client, event, 'Vestiaire', {
			teamId: team.id,
			freeLocation: 'Hall'
		});
		const shift = await addShift(client, role, '10:00', '12:00', { minVolunteers: 2 });
		await addShift(client, role, '11:00', '14:00', {}, DAY2);
		const alix = await addPerson(client, event, 'Alix Moreau', { phone: '0612345678' });
		await assign(client, shift, alix);
		await addPerson(client, event, 'Maxence Girard-Dupont de la Tour');
		await openApplications(client, event);
		const applicant = await accounts.session(await accounts.create('participant'));
		await apply(applicant, event, 'Lou Garnier', {
			availabilities: [{ startsAt: at(DAY1, '10:00'), endsAt: at(DAY1, '18:00') }],
			wishes: [{ postId: role.id, startsAt: at(DAY1, '14:00'), endsAt: at(DAY1, '16:00') }]
		});
		const ids = { role: role.id, shift: shift.id, alix: alix.id, team: team.id };
		for (const path of paths(ids)) {
			await test.step(path || '/', async () => {
				await visit(page, url(event, path));
				await page.waitForLoadState('networkidle');
				await expectNoHorizontalScroll(page);
				await a11y.check();
				if (path !== '/wishes') return;
				await page.getByTestId('wish-adjust').click();
				await expect(page.locator('.bx--modal.is-visible')).toBeVisible();
				await a11y.check({ themes: ['white'] });
			});
		}
	});
}
