/**
 * Données d'un évènement, créées par la VRAIE API avec un client connecté (`api.client()` ou
 * `accounts.session(compte)`) : lieu, emplacements, évènement, créneaux, séances, propositions.
 * Le compte qui crée l'évènement en est le gestionnaire.
 */
import { randomUUID } from 'node:crypto';
import type { Page } from '@playwright/test';
import { uploadImage } from '../public-support.ts';
import { expect as baseExpect, expectNoHorizontalScroll, type BackendClient } from './index.ts';

export * from './index.ts';

/** Vrai backend (serveur PHP de développement, partagé entre les tests) : attentes plus longues. */
export const expect = baseExpect.configure({ timeout: 15_000 });

export const ZONE = 'Europe/Paris';
export const DAY1 = '2027-06-12';
export const DAY2 = '2027-06-13';
/** Heure d'été : tout le mois de juin est à +02:00. */
export const at = (day: string, time: string) => `${day}T${time}:00+02:00`;

type Json = Record<string, unknown>;
const send = async <T = Json>(
	client: BackendClient,
	method: string,
	path: string,
	body: Json = {},
	status = 201
) => (await client.expect(status, method, path, body)) as T;

export type Venue = {
	id: string;
	name: string;
	floor: string;
	hall: string;
	a1: string;
	a2: string;
};

/** Lieu : « Rez-de-chaussée » › « Grande salle » › « Stand A1 », « Stand A2 ». */
export async function createVenue(client: BackendClient, name: string): Promise<Venue> {
	const venue = await send<{ id: string }>(client, 'POST', '/api/venues', {
		name,
		address: '1 rue des Dés',
		city: 'Lyon'
	});
	const location = async (type: string, label: string, parentId: string | null) =>
		(
			await send<{ id: string }>(client, 'POST', `/api/venues/${venue.id}/locations`, {
				type,
				name: label,
				parentId
			})
		).id;
	const floor = await location('floor', 'Rez-de-chaussée', null);
	const hall = await location('room', 'Grande salle', floor);
	const a1 = await location('booth', 'Stand A1', hall);
	const a2 = await location('booth', 'Stand A2', hall);
	return { id: venue.id, name, floor, hall, a1, a2 };
}

/** Plan publié du lieu : « Stand A1 » en repère. */
export async function createPublishedMap(client: BackendClient, venue: Venue) {
	const map = await send<{ id: string }>(client, 'POST', `/api/venues/${venue.id}/maps`, {
		name: 'Plan général',
		imageId: await uploadImage(client, `/api/venues/${venue.id}/files`),
		subjectLocationId: null
	});
	await send(client, 'POST', `/api/maps/${map.id}/elements`, {
		locationId: venue.a1,
		shape: 'marker',
		points: [{ x: 0.4, y: 0.5 }]
	});
	const { version } = await send<{ version: number }>(
		client,
		'GET',
		`/api/maps/${map.id}`,
		undefined,
		200
	);
	await send(client, 'POST', `/api/maps/${map.id}/publish`, { version }, 200);
	return map;
}

export type SeededEvent = { id: string; slug: string; version: number; name: string; venue: Venue };

/** Évènement du samedi 12 juin 2027, 9 h, au dimanche 13, 18 h (Paris), en brouillon. */
export async function createEvent(
	client: BackendClient,
	options: { name?: string; published?: boolean; open?: boolean } = {}
): Promise<SeededEvent> {
	// Au hasard : plusieurs processus créent des évènements à la même milliseconde.
	const suffix = randomUUID().slice(0, 8);
	const name = options.name ?? `Festival ${suffix}`;
	const venue = await createVenue(client, `Maison des jeux ${suffix}`);
	let event = await send<SeededEvent>(client, 'POST', '/api/events', {
		name,
		venueId: venue.id,
		startsAt: at(DAY1, '09:00'),
		endsAt: at(DAY2, '18:00'),
		timezone: ZONE,
		description: '<p>Deux jours de jeux.</p>',
		proposalsOpen: options.open ?? false,
		registrationsOpen: options.open ?? false
	});
	if (options.published) {
		event = await send<SeededEvent>(
			client,
			'POST',
			`/api/events/${event.id}/publish`,
			{ version: event.version },
			200
		);
	}
	return { ...event, venue };
}

export type Slot = { id: string; version: number };

export const createSlot = (
	client: BackendClient,
	event: SeededEvent,
	locationId: string,
	from: string,
	to: string,
	extra: Json = {},
	day = DAY1
) =>
	send<Slot>(client, 'POST', `/api/events/${event.id}/time-slots`, {
		locationId,
		startsAt: at(day, from),
		endsAt: at(day, to),
		...extra
	});

export type Session = { id: string; version: number; title: string; timeSlotId: string };

/** Séance d'une activité de l'organisation, dans un créneau vide. */
export const createSession = (client: BackendClient, slot: Slot, name: string, extra: Json = {}) =>
	send<Session>(client, 'POST', `/api/time-slots/${slot.id}/organization-session`, {
		name,
		type: 'workshop',
		hostDisplayName: 'Club de la Tour',
		...extra
	});

/** Proposition envoyée par le compte du client (l'évènement doit être publié et ouvert). */
export const submitProposal = (
	client: BackendClient,
	event: SeededEvent,
	name: string,
	suggestions: Json[] = []
) =>
	send<{ id: string; version: number }>(client, 'POST', `/api/events/${event.id}/proposals`, {
		newActivity: {
			name,
			type: 'board_game',
			description: '<p>Une partie découverte.</p>',
			usualDurationMinutes: 120,
			maxParticipants: 6
		},
		desiredSessionCount: 1,
		suggestions,
		message: 'Disponible tout le week-end.'
	});

/** Notifications : SvelteAdmin dans l'organisation, `FeedbackHost` ailleurs. */
export const toast = (page: Page, text: string | RegExp) =>
	page
		.locator('.bx--toast-notification, [data-testid="notifications"]')
		.filter({ hasText: text })
		.first();

export const title = (page: Page) => page.getByTestId('page-title');

export const modalPrimary = (page: Page) =>
	page.locator('.bx--modal.is-visible .bx--modal-footer .bx--btn:not(.bx--btn--secondary)');

export const eventUrl = (event: { id: string }, path = '') =>
	`/fr/manage/events/${event.id}${path}`;

/**
 * Pas de défilement horizontal, souris écartée : `a11y.check()` la laisse sur la bascule de thème,
 * dont l'infobulle (socle) déborde du bord droit dans Firefox.
 */
export async function expectPageFits(page: Page) {
	await page.mouse.move(0, 0);
	await expect(page.locator('.bx--tooltip-portal')).toHaveCount(0);
	await expectNoHorizontalScroll(page);
}
