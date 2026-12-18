/**
 * Données réelles des tests de « Mon espace », créées par l'API : une convention publiée, ses
 * séances animées par un compte, ses postes bénévoles ; lecture des e-mails de test (Mailpit).
 * Utilisé seulement par `e2e/account*.spec.ts` et `e2e/activities*.spec.ts`.
 */
import { addDays, dayOf } from '#lib/site/schedule.ts';

/** Client d'API connecté (`BackendClient` des fixtures Playwright). */
export type Client = {
	expect(status: number, method: string, path: string, body?: unknown): Promise<unknown>;
};
type Json = Record<string, unknown>;
type Item = Json & { id: string; version: number };

export const ZONE = 'Europe/Paris';
export const unique = (): string => crypto.randomUUID().slice(0, 8);
export const testAddress = (): string => `f2-${crypto.randomUUID()}@e2e.invalid`;

/** Instant d'une heure murale de Paris. */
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

export class Convention {
	readonly name = `Convention ${unique()}`;
	/** Veille, aujourd'hui, demain, après-demain à Paris. */
	readonly days: [string, string, string, string];
	readonly admin: Client;
	id = '';
	slug = '';
	hall = '';
	room = '';

	constructor(admin: Client) {
		this.admin = admin;
		const today = dayOf(new Date(), ZONE);
		this.days = [addDays(today, -1), today, addDays(today, 1), addDays(today, 2)];
	}

	static async create(admin: Client): Promise<Convention> {
		const convention = new Convention(admin);
		const venue = await convention.post('/api/venues', {
			name: `Palais ${unique()}`,
			address: '1 place du Marché',
			city: 'Lyon'
		});
		const place = async (type: string, name: string, parentId: string | null) =>
			(await convention.post(`/api/venues/${venue.id}/locations`, { type, name, parentId })).id;
		const floor = await place('floor', 'Rez-de-chaussée', null);
		convention.hall = await place('room', 'Grande salle', floor);
		convention.room = await place('room', 'Salle Ada', floor);
		const event = await convention.post('/api/events', {
			name: convention.name,
			venueId: venue.id,
			startsAt: at(convention.days[0], '09:00'),
			endsAt: at(convention.days[3], '20:00'),
			timezone: ZONE,
			description: '<p>Trois jours de jeux et de rencontres.</p>',
			proposalsOpen: true,
			registrationsOpen: true,
			volunteerApplicationsOpen: true
		});
		convention.id = event.id;
		const published = (await admin.expect(200, 'POST', `/api/events/${event.id}/publish`, {
			version: event.version
		})) as { slug: string };
		convention.slug = published.slug;
		await convention.settings({});
		// Un programme ne se publie qu'avec au moins une séance visible.
		await convention.session('Ouverture', [convention.days[3], '09:00', '09:30'], {
			access: 'free',
			registrationsOpen: false,
			capacity: null,
			maxGroupSize: 1
		});
		await admin.expect(200, 'POST', `/api/events/${event.id}/publish-schedule`, {
			version: await convention.version()
		});
		return convention;
	}

	async post(path: string, body: Json, status = 201): Promise<Item> {
		return (await this.admin.expect(status, 'POST', path, body)) as Item;
	}

	async version(): Promise<number> {
		return ((await this.admin.expect(200, 'GET', `/api/events/${this.id}`)) as Item).version;
	}

	async settings(changes: Json): Promise<void> {
		await this.admin.expect(200, 'PUT', `/api/events/${this.id}/settings`, {
			proposalsOpen: true,
			registrationsOpen: true,
			volunteerApplicationsOpen: true,
			hostsManageRegistrations: true,
			accountRequiredForRegistration: false,
			version: await this.version(),
			...changes
		});
	}

	slot(day: string, from: string, to: string, extra: Json = {}): Promise<Item> {
		return this.post(`/api/events/${this.id}/time-slots`, {
			locationId: this.room,
			startsAt: at(day, from),
			endsAt: at(day, to),
			exclusive: false,
			...extra
		});
	}

	private async configure(session: Item, settings: Json): Promise<void> {
		await this.admin.expect(200, 'PUT', `/api/sessions/${session.id}/settings`, {
			visible: true,
			access: 'registration',
			registrationsOpen: true,
			capacity: 12,
			maxGroupSize: 6,
			version: session.version,
			...settings
		});
	}

	/** Séance de l'organisation (Grande salle), ouverte aux inscriptions. */
	async session(
		title: string,
		[day, from, to]: [string, string, string],
		settings: Json = {}
	): Promise<string> {
		const slot = await this.slot(day, from, to, { locationId: this.hall });
		const session = await this.post(`/api/time-slots/${slot.id}/organization-session`, {
			name: title,
			type: 'board_game',
			hostDisplayName: 'La ludothèque'
		});
		await this.configure(session, settings);
		return session.id;
	}

	/** Activité proposée par `host`. */
	async propose(host: Client, name: string): Promise<{ proposalId: string; activityId: string }> {
		const proposal = (await host.expect(201, 'POST', `/api/events/${this.id}/proposals`, {
			newActivity: {
				name,
				type: 'role_playing_game',
				description: '<p>Une aventure pour débuter.</p>',
				audience: 'Dès 12 ans',
				requiredEquipment: 'Une table ronde'
			},
			desiredSessionCount: 1,
			suggestions: [],
			message: null
		})) as Item & { activityId: string };
		return { proposalId: proposal.id, activityId: proposal.activityId };
	}

	async shortlist(proposalId: string): Promise<Item> {
		const path = `/api/proposals/${proposalId}`;
		const proposal = (await this.admin.expect(200, 'GET', path)) as Item;
		return this.post(`${path}/shortlist`, { version: proposal.version }, 200);
	}

	/** Séance animée par `host` (Salle Ada) : proposition placée par l'organisation. */
	async hosted(
		host: Client,
		name: string,
		[day, from, to]: [string, string, string],
		settings: Json = {}
	): Promise<{ sessionId: string; proposalId: string; activityId: string }> {
		const ids = await this.propose(host, name);
		const slot = await this.slot(day, from, to, { equipment: '1 table, 6 chaises' });
		const proposal = await this.shortlist(ids.proposalId);
		const session = await this.post(`/api/proposals/${ids.proposalId}/place`, {
			version: proposal.version,
			timeSlotId: slot.id
		});
		await this.configure(session, settings);
		return { ...ids, sessionId: session.id };
	}

	register(who: Client, sessionId: string, name: string, partySize = 1): Promise<unknown> {
		return who.expect(201, 'POST', `/api/public/sessions/${sessionId}/registrations`, {
			name,
			partySize,
			companions: []
		});
	}

	async volunteerPost(name: string): Promise<string> {
		return (
			await this.post(`/api/events/${this.id}/volunteer-posts`, {
				name,
				publicDescription: 'Orienter le public à l’entrée.',
				instructions: 'Badge à retirer au point info.\nVenir 10 minutes avant.',
				locationId: this.hall,
				public: true
			})
		).id;
	}

	async shift(
		postId: string,
		[day, from, to]: [string, string, string],
		extra: Json = {}
	): Promise<string> {
		return (
			await this.post(`/api/volunteer-posts/${postId}/shifts`, {
				startsAt: at(day, from),
				endsAt: at(day, to),
				minVolunteers: 1,
				...extra
			})
		).id;
	}

	/** Candidature d'une personne connectée ; rend son identifiant dans « Mon bénévolat ». */
	async apply(who: Client, name: string, body: Json = {}): Promise<string> {
		await who.expect(201, 'POST', `/api/public/events/${this.slug}/volunteers`, {
			name,
			anywhere: true,
			wishes: [],
			availabilities: [
				{ startsAt: at(this.days[2], '08:00'), endsAt: at(this.days[2], '20:00') },
				{ startsAt: at(this.days[3], '08:00'), endsAt: at(this.days[3], '20:00') }
			],
			...body
		});
		const mine = (await who.expect(200, 'GET', '/api/me/volunteering')) as { member: Json[] };
		return String(mine.member.find(({ eventId }) => eventId === this.id)?.id);
	}

	async decide(volunteerId: string, decision: 'accept' | 'decline', body: Json = {}) {
		const volunteer = (await this.admin.expect(
			200,
			'GET',
			`/api/volunteers/${volunteerId}`
		)) as Item;
		await this.admin.expect(200, 'POST', `/api/volunteers/${volunteerId}/${decision}`, {
			version: volunteer.version,
			...body
		});
	}

	assign(shiftId: string, volunteerId: string): Promise<Item> {
		return this.post(`/api/volunteer-shifts/${shiftId}/assignments`, { volunteerId });
	}
}

/** Lien `/{langue}/link/{page}#token=…` du dernier e-mail reçu par UNE adresse de ce test. */
export async function linkFromMail(address: string, linkPage: string): Promise<string> {
	const mailpit = process.env.MAILPIT_URL;
	if (!mailpit) throw new Error('MAILPIT_URL absent : lancez ces tests par `make e2e`.');
	const pattern = new RegExp(`https?://\\S+?(/(?:fr|en)/link/${linkPage}#token=[\\w-]+)`);
	for (let attempt = 0; attempt < 50; attempt += 1) {
		// eslint-disable-next-line no-restricted-globals -- boîte de test, hors de l'application
		const read = async (path: string) => (await fetch(`${mailpit}/api/v1/${path}`)).json();
		const found = (await read(`search?query=${encodeURIComponent(`to:"${address}"`)}`)) as {
			messages: { ID: string }[];
		};
		for (const { ID } of found.messages) {
			const link = pattern.exec(((await read(`message/${ID}`)) as { Text: string }).Text)?.[1];
			if (link) return link;
		}
		await new Promise((resolve) => setTimeout(resolve, 300));
	}
	throw new Error(`Aucun e-mail « ${linkPage} » pour ${address}`);
}
