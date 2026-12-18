/**
 * Accessibilité de CHAQUE page (FS A11Y-02, A11Y-07, A11Y-09), contre le vrai backend : 0 violation
 * axe dans les deux thèmes, un seul `h1`, pas de défilement horizontal à 320 px. La liste des pages
 * est comparée au disque : une page ajoutée sans être visitée ici fait échouer le premier test.
 *
 * `SHOTS_DIR` : captures pour la relecture visuelle ; `A11Y_LOCALE=en` : version anglaise.
 */
import { readdirSync } from 'node:fs';
import type { Page } from '@playwright/test';
import { EXCLUDED_ROUTES } from './a11y-exclusions.ts';
import {
	at,
	createEvent,
	createPublishedMap,
	createSession,
	createSlot,
	DAY1,
	expect,
	expectNoHorizontalScroll,
	submitProposal,
	test,
	type BackendClient
} from './fixtures/events.ts';

const DIR = process.env.SHOTS_DIR ?? '';
const LOCALE = process.env.A11Y_LOCALE === 'en' ? 'en' : 'fr';

type Ref = { id: string; version: number };
type Ids = Record<string, string>;
/** Page → paramètres propres à cette page (`{ '[id]': 'event' }` : nom dans `Ids`). */
type Routes = Record<string, Ids>;

const LINK = { '#': 'token=jeton-inconnu' };

const ANONYMOUS: Routes = {
	'/': {},
	'/contact': {},
	'/legal': {},
	'/privacy': {},
	'/registrations': {},
	'/e/[slug]': {},
	'/e/[slug]/schedule': {},
	'/e/[slug]/maps': {},
	'/e/[slug]/volunteer': {},
	'/e/[slug]/locations/[id]': { '[id]': 'location' },
	'/e/[slug]/sessions/[id]': { '[id]': 'session' },
	'/link/registration-confirm': LINK,
	'/link/registration': LINK,
	'/link/unsubscribe': LINK,
	'/link/volunteering-confirm': LINK,
	'/link/volunteering': LINK,
	'/link/account-invitation': LINK,
	'/link/email-change-cancel': LINK,
	'/link/email-change': LINK,
	'/link/invitation': LINK,
	'/link/reset-password': LINK,
	'/link/verify-email': LINK,
	'/account/forgot-password': {},
	'/account/login': {},
	'/account/propose': {},
	'/account/register': {},
	'/account/resend-verification': {},
	'/[...path]': {}
};

const ACCOUNT: Routes = {
	'/account': {},
	'/account/activities': {},
	'/account/activities/new': {},
	'/account/activities/[id]': { '[id]': 'activity' },
	'/account/activities/[id]/edit': { '[id]': 'activity' },
	'/account/invitations': {},
	'/account/proposals/[id]': { '[id]': 'proposal' },
	'/account/registrations': {},
	'/account/registrations/[id]': { '[id]': 'registration' },
	'/account/sessions/[id]': { '[id]': 'hosted' },
	'/account/settings': {},
	'/account/volunteering': {},
	'/account/volunteering/[id]': { '[id]': 'volunteering' }
};

const EVENT: Routes = Object.fromEntries(
	[
		'',
		'/badges',
		'/badges/new',
		'/badges/[typeId]',
		'/badges/[typeId]/settings',
		'/proposals',
		'/proposals/[proposalId]',
		'/proposals/requests',
		'/registrations',
		'/registrations/people',
		'/registrations/print',
		'/registrations/sessions/[sessionId]',
		'/schedule',
		'/schedule/activities',
		'/schedule/print',
		'/schedule/series',
		'/schedule/sessions/[sessionId]',
		'/schedule/slots/new',
		'/schedule/slots/[slotId]',
		'/settings',
		'/settings/dates',
		'/settings/journal',
		'/settings/managers',
		'/settings/maps',
		'/settings/openings',
		'/settings/publication'
	].map((path) => [`/manage/events/[id]${path}`, { '[id]': 'event' }])
);

const VOLUNTEERS: Routes = Object.fromEntries(
	[
		'',
		'/exports',
		'/people',
		'/people/new',
		'/people/[personId]',
		'/planning',
		'/posts/new',
		'/posts/[postId]',
		'/requests',
		'/shifts/new',
		'/shifts/[shiftId]',
		'/shifts/[shiftId]/edit',
		'/teams',
		'/teams/new',
		'/teams/[teamId]',
		'/today',
		'/wishes'
	].map((path) => [`/manage/events/[id]/volunteers${path}`, { '[id]': 'event' }])
);

const INSTANCE: Routes = {
	'/manage': {},
	'/manage/events': {},
	'/manage/events/new': {},
	'/manage/instance': {},
	'/manage/instance/audit': {},
	'/manage/instance/events': {},
	'/manage/instance/settings': {},
	'/manage/instance/users': {},
	'/manage/instance/users/invite': {},
	'/manage/instance/users/[id]': { '[id]': 'user' },
	'/manage/instance/venues': {},
	'/manage/venues': {},
	'/manage/venues/new': {},
	...Object.fromEntries(
		[
			'',
			'/journal',
			'/locations',
			'/managers',
			'/maps',
			'/maps/[mapId]',
			'/maps/[mapId]/preview',
			'/organizers'
		].map((path) => [`/manage/venues/[id]${path}`, { '[id]': 'venue' }])
	)
};

/** Moitié « programme et inscriptions » des pages d’un évènement, ou l’autre : elles vont de front. */
const part = (routes: Routes, first: boolean): Routes =>
	Object.fromEntries(
		Object.entries(routes).filter(([route]) => /\/(schedule|registrations)/.test(route) === first)
	);

function routesOnDisk(): string[] {
	const root = new URL('../src/routes/', import.meta.url);
	return readdirSync(root, { recursive: true, encoding: 'utf8' })
		.filter((file) => file.endsWith('+page.svelte'))
		.map((file) =>
			`/${file}`
				.replace('/[locale=locale]', '')
				.replace(/\/\([^)]+\)/g, '')
				.replace(/\/\+page\.svelte$/, '')
		)
		.map((path) => path || '/')
		.sort();
}

/** Un évènement où chaque page a quelque chose à montrer ; le compte du client y tient tous les rôles. */
async function seed(client: BackendClient): Promise<Ids> {
	const post = async (path: string, body: object, status = 201) =>
		(await client.expect(status, 'POST', path, body)) as Ref;
	const first = async (path: string) => {
		const { member } = (await client.expect(200, 'GET', path)) as { member: Ref[] };
		expect(member.length, path).toBeGreaterThan(0);
		return (member[0] as Ref).id;
	};
	const event = await createEvent(client, { published: true, open: true });
	const base = `/api/events/${event.id}`;
	const map = await createPublishedMap(client, event.venue);

	const slot = await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	const session = await createSession(client, slot, 'Atelier peinture');
	await client.expect(200, 'PUT', `/api/sessions/${session.id}/settings`, {
		visible: true,
		access: 'registration',
		registrationsOpen: true,
		capacity: 12,
		maxGroupSize: 4,
		version: session.version
	});

	// Animateur de sa propre séance : proposition retenue puis placée ; une autre attend.
	const own = await submitProposal(client, event, 'Initiation au go');
	const kept = await post(`/api/proposals/${own.id}/shortlist`, { version: own.version }, 200);
	const free = await createSlot(client, event, event.venue.a2, '14:00', '16:00');
	await post(`/api/proposals/${own.id}/place`, { version: kept.version, timeSlotId: free.id });
	const waiting = await submitProposal(client, event, 'Tournoi d’échecs', [
		{ startsAt: at(DAY1, '16:00'), endsAt: at(DAY1, '18:00'), locationId: event.venue.a1 }
	]);
	const { member } = (await client.expect(200, 'GET', `${base}/sessions`)) as { member: Ref[] };
	const hosted = member.find(({ id }) => id !== session.id)?.id ?? '';

	const { version } = (await client.expect(200, 'GET', base)) as Ref;
	const settings = (await client.expect(200, 'PUT', `${base}/settings`, {
		proposalsOpen: true,
		registrationsOpen: true,
		volunteerApplicationsOpen: true,
		hostsManageRegistrations: true,
		accountRequiredForRegistration: false,
		version
	})) as Ref;
	await post(`${base}/publish-schedule`, { version: settings.version }, 200);
	await post(`/api/public/sessions/${session.id}/registrations`, { name: 'Sam', partySize: 2 });
	await post(`/api/sessions/${hosted}/volunteer-requests`, { count: 2 });

	const team = await post(`${base}/volunteer-teams`, { name: 'Accueil', color: '#0f62fe' });
	const role = await post(`${base}/volunteer-posts`, {
		name: 'Entrée',
		public: true,
		teamId: team.id
	});
	const shift = await post(`/api/volunteer-posts/${role.id}/shifts`, {
		startsAt: at(DAY1, '10:00'),
		endsAt: at(DAY1, '12:00'),
		minVolunteers: 2,
		maxVolunteers: 4,
		selfService: true
	});
	const person = await post(`${base}/volunteers`, { name: 'Alix Moreau' });
	await post(`/api/volunteer-shifts/${shift.id}/assignments`, { volunteerId: person.id });
	await post(`/api/public/events/${event.slug}/volunteers`, {
		name: 'Sam',
		wishes: [{ postId: role.id, startsAt: at(DAY1, '14:00'), endsAt: at(DAY1, '16:00') }]
	});
	const badge = await post(`${base}/badge-types`, {
		name: 'Presse',
		printedLabel: 'PRESSE',
		color: '#f1c21b',
		format: 'card_86x54'
	});
	await client.call('POST', `/api/badge-types/${badge.id}/entries/add`, {
		entries: [{ name: 'Andrea Costa' }]
	});

	return {
		'[slug]': event.slug,
		'[slotId]': slot.id,
		'[sessionId]': session.id,
		'[proposalId]': waiting.id,
		'[teamId]': team.id,
		'[postId]': role.id,
		'[shiftId]': shift.id,
		'[personId]': person.id,
		'[typeId]': badge.id,
		'[mapId]': map.id,
		'[...path]': 'adresse-inconnue',
		event: event.id,
		venue: event.venue.id,
		location: event.venue.hall,
		session: session.id,
		hosted,
		proposal: waiting.id,
		activity: await first('/api/me/activities'),
		registration: await first('/api/me/registrations'),
		volunteering: await first('/api/me/volunteering')
	};
}

function address(route: string, parameters: Ids, ids: Ids): string {
	const path = route.replace(/\[[^\]]+\]/g, (name) => {
		const value = ids[parameters[name] ?? name];
		if (!value) throw new Error(`${route} : pas de valeur pour ${name}`);
		return value;
	});
	return `/${LOCALE}${path === '/' ? '' : path}${parameters['#'] ? `#${parameters['#']}` : ''}`;
}

async function visit(
	page: Page,
	routes: Routes,
	ids: Ids,
	check: (route: string) => Promise<void>
) {
	const size = page.viewportSize();
	if (!size) throw new Error('Fenêtre sans dimensions');
	for (const [route, parameters] of Object.entries(routes)) {
		// `soft` : une passe rend compte de toutes les pages, pas seulement de la première en défaut.
		await test.step(route, async () => {
			const problem = await (async () => {
				// La page vide entre deux : un simple changement de fragment ne rechargerait rien.
				await page.goto('about:blank');
				await page.goto(address(route, parameters, ids));
				await expect(page.locator('h1').first()).toBeVisible({ timeout: 20_000 });
				await page.waitForLoadState('networkidle');
				await expect(page.getByText(/^(Chargement|Loading)…$/)).toHaveCount(0);
				await expect(page.locator('h1')).toHaveCount(1);
				if (DIR) {
					const name = route.replace(/[^a-z]+/gi, '-').replace(/^-|-$/g, '') || 'accueil';
					await page.screenshot({ path: `${DIR}/${LOCALE}-${name}.png`, fullPage: true });
				}
				await check(route);
				await page.mouse.move(0, 0);
				await page.setViewportSize({ width: 320, height: 800 });
				await expectNoHorizontalScroll(page);
			})().then(
				() => '',
				(error: Error) => error.message
			);
			await page.setViewportSize(size);
			expect.soft(problem, route).toBe('');
		});
	}
}

test.describe.configure({ timeout: 420_000 });
test.skip(
	({ browserName, isMobile }) => browserName !== 'chromium' || isMobile,
	'Un moteur suffit : axe lit le DOM, et la largeur de 320 px est essayée ici.'
);

test('chaque page est visitée ou écartée avec une raison', () => {
	const visited = Object.keys({
		...ANONYMOUS,
		...ACCOUNT,
		...EVENT,
		...VOLUNTEERS,
		...INSTANCE,
		...EXCLUDED_ROUTES
	});
	expect(visited.sort()).toEqual(routesOnDisk());
});

test('site public et liens, sans compte', async ({ page, api, accounts, a11y }) => {
	const ids = await seed(await accounts.session(await accounts.create('admin')));
	api.useRealBackend();
	// La page d'erreur, hors des trois zones, n'a pas de bascule de thème.
	await visit(page, ANONYMOUS, ids, (route) =>
		a11y.check(route === '/[...path]' ? { themes: ['white'] } : {})
	);
});

for (const [name, routes] of [
	['espace personnel', ACCOUNT],
	['évènement : programme et inscriptions', part(EVENT, true)],
	['évènement : tableau de bord, badges, propositions, réglages', part(EVENT, false)],
	['bénévoles d’un évènement', VOLUNTEERS],
	['lieux et instance', INSTANCE]
] as const) {
	test(name, async ({ page, api, loginAs, a11y }) => {
		const account = await loginAs('superAdmin', { real: true });
		const ids = { ...(await seed(api.client())), user: account.id };
		await visit(page, routes, ids, () => a11y.check());
	});
}
