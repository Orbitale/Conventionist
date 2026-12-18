/**
 * Données réelles des tests du site public : un lieu, un évènement publié et son programme, créés
 * par l'API avec un vrai compte administrateur, neufs à chaque test. Les e-mails sont relevés dans
 * Mailpit, uniquement ceux adressés aux adresses `f1-…@e2e.invalid` créées ici.
 */
import { randomUUID } from 'node:crypto';
import { addDays, dayOf } from '../src/lib/site/schedule.ts';
import { samplePlanPng } from '../src/lib/venues/testing/png.ts';
import { allowedOrigin, apiUrl, SESSION_COOKIE } from './fixtures/backend.ts';
import { expect, test as base, type BackendClient } from './fixtures/index.ts';

export * from './fixtures/index.ts';

export const ZONE = 'Europe/Paris';

type Item = { id: string; version: number };

export type Festival = {
	name: string;
	slug: string;
	/** Veille, jour même, lendemain et surlendemain, dans le fuseau de l'évènement. */
	days: [string, string, string, string];
	client: BackendClient;
	eventId: string;
	locations: { floor: string; hall: string; ada: string; booth: string };
	/** Identifiants des séances par nom court. */
	sessions: Record<'now' | 'afternoon' | 'night' | 'open' | 'full' | 'cancelled', string>;
	version(): Promise<number>;
};

/** Instant ISO d'une heure locale de Paris (hors changement d'heure ambigu). */
export function at(day: string, time: string): string {
	for (const offset of ['+01:00', '+02:00']) {
		const iso = `${day}T${time}:00${offset}`;
		const local = new Intl.DateTimeFormat('en-GB', {
			timeZone: ZONE,
			hour: '2-digit',
			minute: '2-digit',
			hourCycle: 'h23'
		}).format(new Date(iso));
		if (local === time) return iso;
	}
	throw new Error(`Heure inexistante : ${day} ${time}`);
}

export async function createFestival(
	client: BackendClient,
	options: { schedule?: boolean; accountRequired?: boolean } = {}
): Promise<Festival> {
	const post = async (path: string, body: unknown, status = 201) =>
		(await client.expect(status, 'POST', path, body)) as Item & Record<string, unknown>;
	const suffix = randomUUID().slice(0, 8);
	const today = dayOf(new Date(), ZONE);
	const days = [-1, 0, 1, 2].map((shift) => addDays(today, shift)) as Festival['days'];

	const venue = await post('/api/venues', {
		name: `Maison ${suffix}`,
		address: '1 place du Marché',
		city: 'Lyon'
	});
	const place = async (type: string, name: string, parentId: string | null = null) =>
		(await post(`/api/venues/${venue.id}/locations`, { type, name, parentId })).id;
	const floor = await place('floor', 'Rez-de-chaussée');
	const hall = await place('room', 'Grande salle', floor);
	const ada = await place('room', 'Salle Ada', floor);
	const booth = await place('booth', 'Stand A', hall);

	const name = `Festival ${suffix}`;
	const event = await post('/api/events', {
		name,
		venueId: venue.id,
		startsAt: at(days[0], '09:00'),
		endsAt: at(days[3], '20:00'),
		timezone: ZONE,
		description: '<p>Un festival <strong>de test</strong>.</p>',
		registrationsOpen: true,
		volunteerApplicationsOpen: true
	});
	const readEvent = async () =>
		(await client.expect(200, 'GET', `/api/events/${event.id}`)) as Item & { slug: string };
	const version = async () => (await readEvent()).version;

	// Plan : la grande salle et son stand en polygones, la salle Ada en repère.
	const map = await post(`/api/venues/${venue.id}/maps`, {
		name: 'Plan général',
		imageId: await uploadImage(client, `/api/venues/${venue.id}/files`),
		subjectLocationId: null
	});
	const box = (x1: number, y1: number, x2: number, y2: number) => [
		{ x: x1, y: y1 },
		{ x: x2, y: y1 },
		{ x: x2, y: y2 },
		{ x: x1, y: y2 }
	];
	const element = (locationId: string, shape: string, points: unknown) =>
		post(`/api/maps/${map.id}/elements`, { locationId, shape, points });
	await element(hall, 'polygon', box(0.05, 0.1, 0.55, 0.9));
	await element(booth, 'polygon', box(0.1, 0.15, 0.25, 0.4));
	await element(ada, 'marker', [{ x: 0.8, y: 0.5 }]);
	const freshMap = (await client.expect(200, 'GET', `/api/maps/${map.id}`)) as Item;
	await client.expect(200, 'POST', `/api/maps/${map.id}/publish`, { version: freshMap.version });

	const session = async (
		locationId: string,
		start: string,
		end: string,
		title: string,
		type: string,
		settings: Record<string, unknown>
	): Promise<string> => {
		const slot = await post(`/api/events/${event.id}/time-slots`, {
			locationId,
			startsAt: start,
			endsAt: end,
			exclusive: false
		});
		const created = await post(`/api/time-slots/${slot.id}/organization-session`, {
			name: title,
			type,
			audience: type === 'talk' ? 'Adultes' : 'Tout public',
			hostDisplayName: 'La ludothèque'
		});
		await client.expect(200, 'PUT', `/api/sessions/${created.id}/settings`, {
			visible: true,
			version: created.version,
			...settings
		});
		return created.id;
	};
	const free = { access: 'free', registrationsOpen: false };
	const open = { access: 'registration', registrationsOpen: true, capacity: 40, maxGroupSize: 6 };

	const sessions = {
		now: await session(
			hall,
			at(days[1], '11:30'),
			at(days[1], '13:00'),
			'Démonstration',
			'other',
			free
		),
		afternoon: await session(
			ada,
			at(days[1], '14:00'),
			at(days[1], '16:00'),
			'Écrire des mondes',
			'talk',
			open
		),
		night: await session(
			ada,
			at(days[1], '22:00'),
			at(days[2], '01:00'),
			'Nocturne',
			'board_game',
			open
		),
		open: await session(
			ada,
			at(days[2], '10:00'),
			at(days[2], '12:00'),
			'Table ouverte',
			'role_playing_game',
			open
		),
		full: await session(
			hall,
			at(days[2], '14:00'),
			at(days[2], '16:00'),
			'Petite salle comble',
			'workshop',
			{
				...open,
				capacity: 2,
				maxGroupSize: 2
			}
		),
		cancelled: await session(
			hall,
			at(days[2], '16:00'),
			at(days[2], '17:00'),
			'Atelier annulé',
			'workshop',
			open
		)
	};
	await post(`/api/sessions/${sessions.full}/registrations`, {
		name: 'Groupe déjà là',
		partySize: 2
	});
	const toCancel = (await client.expect(200, 'GET', `/api/sessions/${sessions.cancelled}`)) as Item;
	await client.expect(200, 'POST', `/api/sessions/${sessions.cancelled}/cancel`, {
		version: toCancel.version,
		reason: 'Intervenante malade.'
	});

	const reception = await post(`/api/events/${event.id}/volunteer-posts`, {
		name: 'Accueil',
		publicDescription: 'Orienter le public.',
		public: true
	});
	await post(`/api/volunteer-posts/${reception.id}/shifts`, {
		startsAt: at(days[2], '09:00'),
		endsAt: at(days[2], '12:00')
	});

	await client.expect(200, 'PUT', `/api/events/${event.id}/displayed-maps`, {
		mapIds: [map.id],
		version: await version()
	});
	await client.expect(200, 'POST', `/api/events/${event.id}/publish`, { version: await version() });
	if (options.accountRequired) {
		await client.expect(200, 'PUT', `/api/events/${event.id}/settings`, {
			proposalsOpen: false,
			registrationsOpen: true,
			volunteerApplicationsOpen: true,
			hostsManageRegistrations: false,
			accountRequiredForRegistration: true,
			version: await version()
		});
	}
	if (options.schedule !== false) {
		await client.expect(200, 'POST', `/api/events/${event.id}/publish-schedule`, {
			version: await version()
		});
	}
	return {
		name,
		slug: (await readEvent()).slug,
		days,
		client,
		eventId: event.id,
		locations: { floor, hall, ada, booth },
		sessions,
		version
	};
}

export async function uploadImage(client: BackendClient, path: string): Promise<string> {
	const form = new FormData();
	form.set(
		'file',
		new Blob([samplePlanPng(800, 500) as BlobPart], { type: 'image/png' }),
		'plan.png'
	);
	const response = await fetch(apiUrl() + path, {
		method: 'POST',
		headers: {
			Accept: 'application/ld+json',
			'X-Conventionist-Client': 'web',
			Origin: allowedOrigin(),
			Cookie: `${SESSION_COOKIE}=${client.token ?? ''}`
		},
		body: form
	});
	const body = (await response.json()) as { id?: string };
	if (response.status !== 201 || !body.id)
		throw new Error(`Envoi du plan : ${response.status} ${JSON.stringify(body)}`);
	return body.id;
}

export const testAddress = () => `f1-${randomUUID()}@e2e.invalid`;

/** Lien `/{langue}/link/{page}#token=…` du dernier message reçu par UNE adresse de ce test. */
export async function linkFromMail(address: string, linkPage: string): Promise<string> {
	const mailpit = process.env.MAILPIT_URL;
	if (!mailpit) throw new Error('MAILPIT_URL absent : lancez ces tests par `make e2e`.');
	let link: string | undefined;
	await expect
		.poll(
			async () => {
				const query = encodeURIComponent(`to:"${address}"`);
				const found = (await (await fetch(`${mailpit}/api/v1/search?query=${query}`)).json()) as {
					messages: { ID: string }[];
				};
				for (const { ID } of found.messages) {
					const message = (await (await fetch(`${mailpit}/api/v1/message/${ID}`)).json()) as {
						Text: string;
					};
					const match = message.Text.match(
						new RegExp(`https?://\\S+(/(?:fr|en)/link/${linkPage}#token=\\S+)`)
					);
					if (match?.[1]) {
						link = match[1];
						return true;
					}
				}
				return false;
			},
			{ message: `e-mail « ${linkPage} » pour ${address}`, timeout: 15_000 }
		)
		.toBe(true);
	return link ?? '';
}

type PublicFixtures = {
	/** Client d'un compte administrateur réel, pour préparer des données. */
	organizer: BackendClient;
	festival: Festival;
};

export const test = base.extend<PublicFixtures>({
	organizer: async ({ api, accounts }, use) => {
		api.useRealBackend();
		await use(await accounts.session(await accounts.create('admin')));
	},
	festival: async ({ organizer }, use) => {
		await use(await createFestival(organizer));
	}
});
