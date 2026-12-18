/**
 * SIMULATION À ÉTAT de l'API « lieux et plans » (domaines Common et Venue du contrat, invitations
 * et journal du lieu), en attendant le backend du chantier C2. Jamais importée par une page.
 *
 * Elle respecte les chemins, méthodes, schémas et codes du contrat (`frontend/openapi.json`,
 * `docs/API-CONTRACT.md`) : les pages écrites contre elle fonctionnent sans retouche devant l'API
 * réelle. Ce que le contrat ne fixe pas (forme des données d'un 409, codes des types d'invitation)
 * est une HYPOTHÈSE, lue de façon tolérante par `#lib/venues/conflicts.ts`.
 *
 * Branchements : Playwright (`e2e/fixtures/venues.ts`) et MSW (`./msw.ts`).
 */
import { anchor } from '#lib/maps/geometry.ts';
import { pngSize, samplePlanPng } from './png.ts';

export type SimRequest = {
	method: string;
	/** Chemin d'API, sans origine ni paramètres. */
	path: string;
	query: URLSearchParams;
	/** Corps JSON déjà lu. */
	body: unknown;
	/** Fichier d'un envoi `multipart/form-data`. */
	upload?: Uint8Array;
};

export type SimResponse = {
	status: number;
	body?: unknown;
	bytes?: Uint8Array;
	headers?: Record<string, string>;
};

/** Compte qui émet la requête, tel que le voit le « serveur ». */
export type SimActor = {
	id: string;
	displayName: string;
	email: string;
	admin: boolean;
	superAdmin: boolean;
};

type LocationType = 'floor' | 'room' | 'booth';
type Point = { x: number; y: number };

type Member = { id: string; userId: string; displayName: string; email: string; addedAt: string };

type Venue = {
	id: string;
	name: string;
	address: string;
	city: string | null;
	contactDetails: string | null;
	accessInfo: string | null;
	accessibilityInfo: string | null;
	version: number;
	managers: Member[];
	organizers: Member[];
};

type Location = {
	id: string;
	venueId: string;
	type: LocationType;
	name: string;
	parentId: string | null;
	position: number;
	active: boolean;
	capacity: number | null;
	accessibilityNotes: string | null;
	equipment: Array<{ name: string; quantity: number }>;
	version: number;
};

type VenueMap = {
	id: string;
	venueId: string;
	name: string;
	imageId: string;
	published: boolean;
	position: number;
	subjectLocationId: string | null;
	version: number;
};

type Element = {
	id: string;
	mapId: string;
	locationId: string;
	shape: 'marker' | 'polygon';
	points: Point[];
	number: number;
	labelHidden: boolean;
	version: number;
};

type StoredFile = { id: string; venueId: string; bytes: Uint8Array; width: number; height: number };

type Invitation = {
	id: string;
	type: string;
	targetId: string;
	email: string;
	createdAt: string;
	expiresAt: string;
};

type Blocker = { code: string; objectType: string; objectId: string | null; label: string };

export const SIM_IDS = {
	venueA: '0195c3a0-0000-7000-8000-00000000f001',
	venueB: '0195c3a0-0000-7000-8000-00000000f002',
	venueManager: '0195c3a0-0000-7000-8000-0000000000a4',
	eventManager: '0195c3a0-0000-7000-8000-0000000000a5',
	otherManager: '0195c3a0-0000-7000-8000-0000000000b1',
	recentManager: '0195c3a0-0000-7000-8000-0000000000b2',
	groundFloor: '0195c3a0-0000-7000-8000-000000001001',
	mainHall: '0195c3a0-0000-7000-8000-000000001002',
	boothA: '0195c3a0-0000-7000-8000-000000001003',
	boothB: '0195c3a0-0000-7000-8000-000000001004',
	blueRoom: '0195c3a0-0000-7000-8000-000000001005',
	firstFloor: '0195c3a0-0000-7000-8000-000000001006',
	greenRoom: '0195c3a0-0000-7000-8000-000000001007',
	generalMap: '0195c3a0-0000-7000-8000-000000002001',
	draftMap: '0195c3a0-0000-7000-8000-000000002002',
	generalImage: '0195c3a0-0000-7000-8000-000000003001'
} as const;

/** Types d'invitation (hypothèse : codes fournis par C2 à travers `InvitationType::code()`). */
export const SIM_INVITATION_TYPES = ['venue_manager', 'venue_authorized_organizer'] as const;

const DAY = 24 * 3600 * 1000;
const NAME_MAX = 120;
const TEXT_MAX = 2000;
const SEPARATOR = ' › ';

const problem = (status: number, extra: Record<string, unknown> = {}): SimResponse => ({
	status,
	body: { type: 'about:blank', title: `HTTP ${status}`, status, ...extra },
	headers: { 'content-type': 'application/problem+json' }
});
const notFound = () => problem(404, { code: 'not_found' });
const conflict = (code: string, data: Record<string, unknown> = {}) =>
	problem(409, { code, detail: code, ...data });
const stale = (version: number) => conflict('stale_object', { currentVersion: version });
const invalid = (violations: Array<{ propertyPath: string; code: string; message: string }>) =>
	problem(422, { violations });
const ok = (body: unknown, status = 200): SimResponse => ({
	status,
	body,
	headers: { 'content-type': 'application/ld+json' }
});
const list = (member: unknown[]): SimResponse => ok({ member, totalItems: member.length });

function paged(member: unknown[], query: URLSearchParams): SimResponse {
	const size = Math.min(Number(query.get('itemsPerPage') ?? '30') || 30, 100);
	const page = Math.max(Number(query.get('page') ?? '1') || 1, 1);
	return ok({ member: member.slice((page - 1) * size, page * size), totalItems: member.length });
}

const record = (body: unknown): Record<string, unknown> =>
	typeof body === 'object' && body !== null ? (body as Record<string, unknown>) : {};

export type VenueSimulation = ReturnType<typeof createVenueSimulation>;

export function createVenueSimulation(options: { now?: () => number } = {}) {
	const now = options.now ?? (() => Date.now());
	const iso = (offset = 0) => new Date(now() + offset).toISOString();
	let counter = 0;
	const newId = () => {
		counter += 1;
		return `0195c3a0-0000-7000-8000-9${String(counter).padStart(11, '0')}`;
	};
	let reauthenticatedAt = Number.NEGATIVE_INFINITY;

	const venues: Venue[] = [
		{
			id: SIM_IDS.venueA,
			name: 'Maison des associations',
			address: '6 cours des Alliés',
			city: 'Rennes',
			contactDetails: 'accueil@maison-des-associations.example',
			accessInfo: 'Métro Charles de Gaulle, bus C1 et C2.',
			accessibilityInfo: 'Entrée de plain-pied, ascenseur vers le premier étage.',
			version: 3,
			managers: [
				{
					id: newId(),
					userId: SIM_IDS.venueManager,
					displayName: 'Gaël Gestionnaire de lieu',
					email: 'a4@simulation.invalid',
					addedAt: iso(-30 * DAY)
				},
				{
					id: newId(),
					userId: SIM_IDS.recentManager,
					displayName: 'Camille Co-gestionnaire',
					email: 'camille@simulation.invalid',
					addedAt: iso(-2 * DAY)
				}
			],
			organizers: [
				{
					id: newId(),
					userId: SIM_IDS.eventManager,
					displayName: 'Élise Gestionnaire d’évènement',
					email: 'a5@simulation.invalid',
					addedAt: iso(-10 * DAY)
				}
			]
		},
		{
			id: SIM_IDS.venueB,
			name: 'Gymnase du Nord',
			address: '1 rue du Nord',
			city: 'Lille',
			contactDetails: null,
			accessInfo: null,
			accessibilityInfo: null,
			version: 1,
			managers: [
				{
					id: newId(),
					userId: SIM_IDS.otherManager,
					displayName: 'Noé du Nord',
					email: 'noe@simulation.invalid',
					addedAt: iso(-60 * DAY)
				}
			],
			organizers: []
		}
	];

	const location = (
		id: string,
		type: LocationType,
		name: string,
		parentId: string | null,
		position: number,
		extra: Partial<Location> = {}
	): Location => ({
		id,
		venueId: SIM_IDS.venueA,
		type,
		name,
		parentId,
		position,
		active: true,
		capacity: null,
		accessibilityNotes: null,
		equipment: [],
		version: 1,
		...extra
	});

	let locations: Location[] = [
		location(SIM_IDS.groundFloor, 'floor', 'Rez-de-chaussée', null, 0),
		location(SIM_IDS.mainHall, 'room', 'Grande salle', SIM_IDS.groundFloor, 0, {
			capacity: 200,
			equipment: [{ name: 'Vidéoprojecteur', quantity: 1 }]
		}),
		location(SIM_IDS.boothA, 'booth', 'Stand A', SIM_IDS.mainHall, 0),
		location(SIM_IDS.boothB, 'booth', 'Stand B', SIM_IDS.mainHall, 1),
		location(SIM_IDS.blueRoom, 'room', 'Salle bleue', SIM_IDS.groundFloor, 1, { capacity: 30 }),
		location(SIM_IDS.firstFloor, 'floor', 'Premier étage', null, 1),
		location(SIM_IDS.greenRoom, 'room', 'Salle verte', SIM_IDS.firstFloor, 0, { capacity: 20 })
	];

	const files = new Map<string, StoredFile>();
	const seedImage = samplePlanPng(600, 400);
	files.set(SIM_IDS.generalImage, {
		id: SIM_IDS.generalImage,
		venueId: SIM_IDS.venueA,
		bytes: seedImage,
		width: 600,
		height: 400
	});

	let maps: VenueMap[] = [
		{
			id: SIM_IDS.generalMap,
			venueId: SIM_IDS.venueA,
			name: 'Plan général',
			imageId: SIM_IDS.generalImage,
			published: true,
			position: 0,
			subjectLocationId: null,
			version: 2
		},
		{
			id: SIM_IDS.draftMap,
			venueId: SIM_IDS.venueA,
			name: 'Premier étage (brouillon)',
			imageId: SIM_IDS.generalImage,
			published: false,
			position: 1,
			subjectLocationId: SIM_IDS.firstFloor,
			version: 1
		}
	];

	const element = (
		mapId: string,
		locationId: string,
		number: number,
		shape: Element['shape'],
		points: Point[]
	): Element => ({
		id: newId(),
		mapId,
		locationId,
		shape,
		points,
		number,
		labelHidden: false,
		version: 1
	});

	let elements: Element[] = [
		element(SIM_IDS.generalMap, SIM_IDS.groundFloor, 1, 'marker', [{ x: 0.08, y: 0.1 }]),
		element(SIM_IDS.generalMap, SIM_IDS.mainHall, 2, 'polygon', [
			{ x: 0.15, y: 0.2 },
			{ x: 0.6, y: 0.2 },
			{ x: 0.6, y: 0.7 },
			{ x: 0.15, y: 0.7 }
		]),
		element(SIM_IDS.generalMap, SIM_IDS.boothA, 3, 'marker', [{ x: 0.25, y: 0.45 }]),
		element(SIM_IDS.generalMap, SIM_IDS.boothB, 4, 'marker', [{ x: 0.5, y: 0.45 }])
	];

	let invitations: Invitation[] = [
		{
			id: newId(),
			type: 'venue_manager',
			targetId: SIM_IDS.venueA,
			email: 'invitee@simulation.invalid',
			createdAt: iso(-DAY),
			expiresAt: iso(6 * DAY)
		}
	];

	/** Ce qui référence un emplacement hors des plans (créneaux d'un évènement non archivé). */
	const locationDependents = new Map<string, { blockers: Blocker[]; hiddenCount: number }>([
		[
			SIM_IDS.blueRoom,
			{
				blockers: [
					{
						code: 'time_slot',
						objectType: 'time_slot',
						objectId: null,
						label: 'Festival du jeu — samedi 10:00–12:00'
					}
				],
				hiddenCount: 2
			}
		]
	]);
	/** Plans affichés par un évènement non archivé : ni dépubliables, ni supprimables. */
	const displayedMaps = new Map<string, Blocker[]>([
		[
			SIM_IDS.generalMap,
			[{ code: 'event_map', objectType: 'event', objectId: null, label: 'Festival du jeu' }]
		]
	]);
	const hostedEvents = new Map<string, unknown[]>([
		[
			SIM_IDS.venueA,
			[
				{
					published: true,
					managed: false,
					name: 'Festival du jeu',
					startsAt: '2027-04-10T09:00:00+02:00',
					endsAt: '2027-04-11T19:00:00+02:00',
					timezone: 'Europe/Paris'
				},
				{ published: false, managed: false }
			]
		]
	]);
	const audit: Array<Record<string, unknown> & { venueId: string }> = [
		{
			venueId: SIM_IDS.venueA,
			id: newId(),
			occurredAt: iso(-2 * DAY),
			action: 'venue.manager_added',
			actorName: 'Gaël Gestionnaire de lieu',
			objectType: 'venue',
			objectId: SIM_IDS.venueA,
			data: { name: 'Camille Co-gestionnaire' }
		}
	];

	function log(venueId: string, action: string, actor: SimActor, data: Record<string, unknown>) {
		audit.unshift({
			venueId,
			id: newId(),
			occurredAt: iso(),
			action,
			actorName: actor.displayName,
			objectType: 'venue',
			objectId: venueId,
			data
		});
	}

	// --- Droits (FS §3.2) : refus = 404, comme l'API réelle ---
	const manages = (actor: SimActor, venue: Venue) =>
		actor.superAdmin || venue.managers.some((manager) => manager.userId === actor.id);
	const reads = (actor: SimActor, venue: Venue) =>
		manages(actor, venue) || venue.organizers.some((member) => member.userId === actor.id);
	const venueOf = (id: string | undefined) => venues.find((venue) => venue.id === id);
	const recentlyAuthenticated = () => now() - reauthenticatedAt <= 10 * 60 * 1000;
	const reauthRequired = () => problem(403, { code: 'reauthentication_required' });

	// --- Emplacements ---
	const children = (venueId: string, parentId: string | null) =>
		locations
			.filter((item) => item.venueId === venueId && item.parentId === parentId)
			.sort((a, b) => a.position - b.position);
	function reindex(venueId: string, parentId: string | null) {
		children(venueId, parentId).forEach((item, index) => (item.position = index));
	}
	function descendants(id: string): Location[] {
		const direct = locations.filter((item) => item.parentId === id);
		return direct.flatMap((item) => [item, ...descendants(item.id)]);
	}
	function ancestors(item: Location): Location[] {
		const parent = locations.find((candidate) => candidate.id === item.parentId);
		return parent ? [...ancestors(parent), parent] : [];
	}
	const fullName = (item: Location) =>
		[...ancestors(item), item].map((part) => part.name).join(SEPARATOR);
	/** Arbre à plat, dans l'ordre d'agencement (parcours préfixe). */
	function ordered(venueId: string, parentId: string | null = null): Location[] {
		return children(venueId, parentId).flatMap((item) => [item, ...ordered(venueId, item.id)]);
	}
	const locationOut = (item: Location) => ({
		id: item.id,
		type: item.type,
		name: item.name,
		position: item.position,
		active: item.active,
		equipment: item.equipment,
		version: item.version,
		...(item.parentId ? { parentId: item.parentId } : {}),
		...(item.capacity !== null ? { capacity: item.capacity } : {}),
		...(item.accessibilityNotes ? { accessibilityNotes: item.accessibilityNotes } : {})
	});
	const PARENT_TYPE: Record<LocationType, LocationType | null> = {
		floor: null,
		room: 'floor',
		booth: 'room'
	};
	function parentAllowed(venueId: string, type: LocationType, parentId: string | null): boolean {
		const expected = PARENT_TYPE[type];
		if (expected === null) return parentId === null;
		const parent = locations.find((item) => item.id === parentId && item.venueId === venueId);
		return parent?.type === expected;
	}

	function nameViolations(raw: unknown, max = NAME_MAX) {
		const name = typeof raw === 'string' ? raw.trim() : '';
		if (name === '')
			return [
				{ propertyPath: 'name', code: 'is_blank', message: 'This value should not be blank.' }
			];
		if (name.length > max)
			return [{ propertyPath: 'name', code: 'too_long', message: 'This value is too long.' }];
		return [];
	}
	const optionalText = (raw: unknown): string | null =>
		typeof raw === 'string' && raw.trim() !== '' ? raw.trim().slice(0, TEXT_MAX) : null;

	// --- Lieux ---
	const venueOut = (venue: Venue) => ({
		id: venue.id,
		name: venue.name,
		address: venue.address,
		locationCount: locations.filter((item) => item.venueId === venue.id).length,
		eventCount: (hostedEvents.get(venue.id) ?? []).length,
		version: venue.version,
		...(venue.city ? { city: venue.city } : {}),
		...(venue.contactDetails ? { contactDetails: venue.contactDetails } : {}),
		...(venue.accessInfo ? { accessInfo: venue.accessInfo } : {}),
		...(venue.accessibilityInfo ? { accessibilityInfo: venue.accessibilityInfo } : {})
	});
	const overviewOut = (venue: Venue) => ({
		id: venue.id,
		name: venue.name,
		address: venue.address,
		...(venue.city ? { city: venue.city } : {}),
		...(venue.accessInfo ? { accessInfo: venue.accessInfo } : {}),
		...(venue.accessibilityInfo ? { accessibilityInfo: venue.accessibilityInfo } : {})
	});

	function venueFields(body: Record<string, unknown>) {
		const violations = nameViolations(body.name);
		const address = typeof body.address === 'string' ? body.address.trim() : '';
		if (address === '')
			violations.push({
				propertyPath: 'address',
				code: 'is_blank',
				message: 'This value should not be blank.'
			});
		else if (address.length > 500)
			violations.push({ propertyPath: 'address', code: 'too_long', message: 'Too long.' });
		return { violations, address };
	}

	// --- Plans ---
	const mapOut = (map: VenueMap) => {
		const file = files.get(map.imageId);
		return {
			id: map.id,
			venueId: map.venueId,
			name: map.name,
			imageId: map.imageId,
			imageWidth: file?.width ?? 0,
			imageHeight: file?.height ?? 0,
			published: map.published,
			position: map.position,
			elementCount: elements.filter((item) => item.mapId === map.id).length,
			version: map.version,
			...(map.subjectLocationId ? { subjectLocationId: map.subjectLocationId } : {})
		};
	};
	const venueMaps = (venueId: string) =>
		maps.filter((map) => map.venueId === venueId).sort((a, b) => a.position - b.position);
	const mapElements = (mapId: string) =>
		elements.filter((item) => item.mapId === mapId).sort((a, b) => a.number - b.number);
	const elementOut = (item: Element) => {
		const place = locations.find((candidate) => candidate.id === item.locationId);
		return {
			id: item.id,
			mapId: item.mapId,
			locationId: item.locationId,
			locationFullName: place ? fullName(place) : '',
			locationType: place?.type ?? 'room',
			shape: item.shape,
			points: item.points,
			number: item.number,
			labelHidden: item.labelHidden,
			version: item.version
		};
	};
	const viewElementOut = (item: Element) => {
		const out = elementOut(item);
		return {
			id: out.id,
			locationId: out.locationId,
			fullName: out.locationFullName,
			type: out.locationType,
			shape: out.shape,
			points: out.points,
			number: out.number,
			labelHidden: out.labelHidden
		};
	};

	function pointsViolations(shape: unknown, raw: unknown) {
		const fail = (code: string) => [{ propertyPath: 'points', code, message: code }];
		if (!Array.isArray(raw)) return fail('invalid_points');
		const valid = raw.every((point) => {
			const { x, y } = record(point);
			return typeof x === 'number' && typeof y === 'number' && x >= 0 && x <= 1 && y >= 0 && y <= 1;
		});
		if (!valid) return fail('point_out_of_range');
		if (shape === 'marker' && raw.length !== 1) return fail('marker_point_count');
		if (shape === 'polygon' && (raw.length < 3 || raw.length > 50))
			return fail('polygon_point_count');
		return [];
	}

	/**
	 * Renumérotation (FS PLAN-07). L'implémentation de référence est côté serveur (chantier C2) :
	 * celle-ci n'en est que la doublure, pour l'aperçu « ancien → nouveau » de l'interface.
	 */
	function renumbering(map: VenueMap): Array<{ element: Element; newNumber: number }> {
		const placed = mapElements(map.id);
		const order = new Map(ordered(map.venueId).map((item, index) => [item.id, index]));
		const byLocation = new Map(placed.map((item) => [item.locationId, item]));
		const parentOf = (item: Element): Element | undefined => {
			const place = locations.find((candidate) => candidate.id === item.locationId);
			if (!place) return undefined;
			return [...ancestors(place)].reverse().flatMap((a) => byLocation.get(a.id) ?? [])[0];
		};
		const floorOrder = (item: Element) => {
			const place = locations.find((candidate) => candidate.id === item.locationId);
			const floor = place ? ([...ancestors(place), place][0] as Location) : undefined;
			return floor ? (order.get(floor.id) ?? 0) : 0;
		};
		const compare = (a: Element, b: Element) => {
			const pa = anchor(a.points);
			const pb = anchor(b.points);
			return (
				floorOrder(a) - floorOrder(b) ||
				Math.floor(pa.y * 20) - Math.floor(pb.y * 20) ||
				pa.x - pb.x ||
				(order.get(a.locationId) ?? 0) - (order.get(b.locationId) ?? 0) ||
				a.id.localeCompare(b.id)
			);
		};
		const result: Array<{ element: Element; newNumber: number }> = [];
		const visit = (parent: Element | undefined) => {
			for (const item of placed
				.filter((candidate) => parentOf(candidate) === parent)
				.sort(compare)) {
				result.push({ element: item, newNumber: result.length + 1 });
				visit(item);
			}
		};
		visit(undefined);
		return result;
	}

	function smallestFree(mapId: string): number {
		const taken = new Set(mapElements(mapId).map((item) => item.number));
		let candidate = 1;
		while (taken.has(candidate)) candidate += 1;
		return candidate;
	}

	// ------------------------------------------------------------------------------------------

	function handleVenues(request: SimRequest, actor: SimActor): SimResponse | undefined {
		const { method, path, query } = request;
		const body = record(request.body);

		if (path === '/api/venues' && method === 'GET') {
			const all = query.get('all') === 'true' && actor.superAdmin;
			const mine = venues.filter(
				(venue) => all || venue.managers.some((manager) => manager.userId === actor.id)
			);
			return paged(mine.map(venueOut), query);
		}
		if (path === '/api/venues' && method === 'POST') {
			if (!actor.admin && !actor.superAdmin) return problem(403);
			const { violations, address } = venueFields(body);
			if (violations.length > 0) return invalid(violations);
			const venue: Venue = {
				id: newId(),
				name: String(body.name).trim(),
				address,
				city: optionalText(body.city),
				contactDetails: null,
				accessInfo: null,
				accessibilityInfo: null,
				version: 1,
				managers: [
					{
						id: newId(),
						userId: actor.id,
						displayName: actor.displayName,
						email: actor.email,
						addedAt: iso()
					}
				],
				organizers: []
			};
			venues.push(venue);
			return ok(venueOut(venue), 201);
		}
		if (path === '/api/organizable-venues' && method === 'GET') {
			return paged(venues.filter((venue) => reads(actor, venue)).map(overviewOut), query);
		}

		const match = /^\/api\/venues\/([^/]+)(?:\/([a-z-]+))?$/.exec(path);
		if (!match) return undefined;
		const venue = venueOf(match[1]);
		const sub = match[2];

		if (
			sub === 'overview' ||
			sub === 'published-maps' ||
			(sub === 'locations' && method === 'GET')
		) {
			if (!venue || !reads(actor, venue)) return notFound();
			if (sub === 'overview') return ok(overviewOut(venue));
			if (sub === 'locations') return list(ordered(venue.id).map(locationOut));
			return list(
				venueMaps(venue.id)
					.filter((map) => map.published)
					.map((map) => {
						const { id, name, imageId, imageWidth, imageHeight, elementCount } = mapOut(map);
						return { id, name, imageId, imageWidth, imageHeight, elementCount };
					})
			);
		}

		if (!venue || !manages(actor, venue)) return notFound();

		if (sub === undefined) {
			if (method === 'GET') return ok(venueOut(venue));
			if (method === 'PUT') {
				if (body.version !== venue.version) return stale(venue.version);
				const { violations, address } = venueFields(body);
				if (violations.length > 0) return invalid(violations);
				venue.name = String(body.name).trim();
				venue.address = address;
				venue.city = optionalText(body.city);
				venue.contactDetails = optionalText(body.contactDetails);
				venue.accessInfo = optionalText(body.accessInfo);
				venue.accessibilityInfo = optionalText(body.accessibilityInfo);
				venue.version += 1;
				return ok(venueOut(venue));
			}
			if (method === 'DELETE') {
				const hosted = hostedEvents.get(venue.id) ?? [];
				if (hosted.length > 0) {
					const readable = hosted
						.map((event) => record(event))
						.filter((event) => event.published === true && typeof event.name === 'string');
					return conflict('has_dependents', {
						blockers: readable.map((event) => ({
							code: 'hosted_event',
							objectType: 'event',
							objectId: null,
							label: String(event.name)
						})),
						hiddenCount: hosted.length - readable.length
					});
				}
				venues.splice(venues.indexOf(venue), 1);
				return { status: 204 };
			}
		}

		if (sub === 'duplicate' && method === 'POST') {
			if (!actor.admin && !actor.superAdmin) return notFound();
			const violations = nameViolations(body.name);
			if (violations.length > 0) return invalid(violations);
			const copy: Venue = {
				...venue,
				id: newId(),
				name: String(body.name).trim(),
				version: 1,
				managers: [
					{
						id: newId(),
						userId: actor.id,
						displayName: actor.displayName,
						email: actor.email,
						addedAt: iso()
					}
				],
				organizers: []
			};
			venues.push(copy);
			const ids = new Map<string, string>();
			for (const item of ordered(venue.id)) {
				const id = newId();
				ids.set(item.id, id);
				locations.push({
					...item,
					id,
					venueId: copy.id,
					parentId: item.parentId ? (ids.get(item.parentId) ?? null) : null,
					equipment: item.equipment.map((equipment) => ({ ...equipment })),
					version: 1
				});
			}
			for (const map of venueMaps(venue.id)) {
				const source = files.get(map.imageId);
				const imageId = newId();
				if (source) files.set(imageId, { ...source, id: imageId, venueId: copy.id });
				const mapId = newId();
				maps.push({
					...map,
					id: mapId,
					venueId: copy.id,
					imageId,
					published: false,
					subjectLocationId: map.subjectLocationId
						? (ids.get(map.subjectLocationId) ?? null)
						: null,
					version: 1
				});
				for (const item of mapElements(map.id)) {
					elements.push({
						...item,
						id: newId(),
						mapId,
						locationId: ids.get(item.locationId) ?? item.locationId,
						points: item.points.map((point) => ({ ...point })),
						version: 1
					});
				}
			}
			log(venue.id, 'venue.duplicated', actor, { name: copy.name });
			return ok(venueOut(copy), 201);
		}

		if (sub === 'hosted-events' && method === 'GET')
			return paged(hostedEvents.get(venue.id) ?? [], query);
		if (sub === 'managers' && method === 'GET') return paged(venue.managers, query);
		if (sub === 'authorized-organizers' && method === 'GET') return paged(venue.organizers, query);
		if (sub === 'audit-logs' && method === 'GET') {
			return paged(
				audit
					.filter((entry) => entry.venueId === venue.id)
					.map((entry) => {
						const { venueId: owner, ...rest } = entry;
						void owner;
						return rest;
					}),
				query
			);
		}

		if (sub === 'locations' && method === 'POST') {
			const violations = nameViolations(body.name);
			const type = body.type as LocationType;
			const parentId = typeof body.parentId === 'string' ? body.parentId : null;
			if (!['floor', 'room', 'booth'].includes(type)) {
				violations.push({ propertyPath: 'type', code: 'invalid_choice', message: 'Invalid type.' });
			} else if (!parentAllowed(venue.id, type, parentId)) {
				violations.push({
					propertyPath: 'parentId',
					code: 'invalid_parent',
					message: 'Invalid parent.'
				});
			}
			if (violations.length > 0) return invalid(violations);
			const created = location(
				newId(),
				type,
				String(body.name).trim(),
				parentId,
				children(venue.id, parentId).length,
				{ venueId: venue.id }
			);
			locations.push(created);
			return ok(locationOut(created), 201);
		}

		if (sub === 'files' && method === 'POST') {
			const size = request.upload ? pngSize(request.upload) : undefined;
			if (!request.upload || !size) {
				return invalid([
					{ propertyPath: 'file', code: 'invalid_image', message: 'Invalid image file.' }
				]);
			}
			const file: StoredFile = { id: newId(), venueId: venue.id, bytes: request.upload, ...size };
			files.set(file.id, file);
			return ok(
				{
					id: file.id,
					mimeType: 'image/png',
					width: size.width,
					height: size.height,
					size: request.upload.length
				},
				201
			);
		}

		if (sub === 'maps' && method === 'GET') return paged(venueMaps(venue.id).map(mapOut), query);
		if (sub === 'maps' && method === 'POST') {
			const violations = nameViolations(body.name);
			const file = files.get(String(body.imageId));
			if (!file || file.venueId !== venue.id) {
				violations.push({
					propertyPath: 'imageId',
					code: 'invalid_file',
					message: 'Unknown file.'
				});
			}
			if (violations.length > 0) return invalid(violations);
			const created: VenueMap = {
				id: newId(),
				venueId: venue.id,
				name: String(body.name).trim(),
				imageId: String(body.imageId),
				published: false,
				position: venueMaps(venue.id).length,
				subjectLocationId:
					typeof body.subjectLocationId === 'string' ? body.subjectLocationId : null,
				version: 1
			};
			maps.push(created);
			return ok(mapOut(created), 201);
		}

		return undefined;
	}

	function handleMembers(request: SimRequest, actor: SimActor): SimResponse | undefined {
		const { method, path } = request;
		const match = /^\/api\/(venue-managers|venue-authorized-organizers)\/([^/]+)$/.exec(path);
		if (!match || method !== 'DELETE') return undefined;
		const managers = match[1] === 'venue-managers';
		for (const venue of venues) {
			const members = managers ? venue.managers : venue.organizers;
			const member = members.find((candidate) => candidate.id === match[2]);
			if (!member) continue;
			if (!manages(actor, venue)) return notFound();
			if (managers) {
				if (!recentlyAuthenticated()) return reauthRequired();
				if (members.length === 1) return conflict('last_manager');
				const self = members.find((candidate) => candidate.userId === actor.id);
				const recent = self && now() - Date.parse(self.addedAt) < 7 * DAY;
				if (!actor.superAdmin && recent && Date.parse(member.addedAt) < Date.parse(self.addedAt)) {
					return conflict('manager_too_recent');
				}
			}
			members.splice(members.indexOf(member), 1);
			log(venue.id, managers ? 'venue.manager_removed' : 'venue.organizer_removed', actor, {
				name: member.displayName
			});
			return { status: 204 };
		}
		return notFound();
	}

	function handleInvitations(request: SimRequest, actor: SimActor): SimResponse | undefined {
		const { method, path, query } = request;
		const body = record(request.body);
		const known = (type: unknown) => (SIM_INVITATION_TYPES as readonly unknown[]).includes(type);

		if (path === '/api/invitations' && method === 'GET') {
			const venue = venueOf(query.get('targetId') ?? '');
			if (!known(query.get('type')) || !venue || !manages(actor, venue)) return notFound();
			return list(
				invitations.filter((item) => item.type === query.get('type') && item.targetId === venue.id)
			);
		}
		if (path === '/api/invitations' && method === 'POST') {
			const venue = venueOf(String(body.targetId ?? ''));
			if (!known(body.type) || !venue || !manages(actor, venue)) return notFound();
			if (body.type === 'venue_manager' && !recentlyAuthenticated()) return reauthRequired();
			const email = typeof body.email === 'string' ? body.email.trim() : '';
			if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email) || email.length > 254) {
				return invalid([
					{ propertyPath: 'email', code: 'invalid_email', message: 'Invalid email address.' }
				]);
			}
			// Réponse identique que le compte existe ou non, et même si l'adresse est déjà invitée (ROL-04).
			const duplicate = invitations.some(
				(item) => item.type === body.type && item.targetId === venue.id && item.email === email
			);
			if (!duplicate) {
				invitations.push({
					id: newId(),
					type: String(body.type),
					targetId: venue.id,
					email,
					createdAt: iso(),
					expiresAt: iso(7 * DAY)
				});
			}
			return { status: 202 };
		}
		const match = /^\/api\/invitations\/([^/]+)$/.exec(path);
		if (match && method === 'DELETE') {
			const invitation = invitations.find((item) => item.id === match[1]);
			const venue = invitation ? venueOf(invitation.targetId) : undefined;
			if (!invitation || !venue || !manages(actor, venue)) return notFound();
			invitations = invitations.filter((item) => item !== invitation);
			return { status: 204 };
		}
		return undefined;
	}

	function handleLocations(request: SimRequest, actor: SimActor): SimResponse | undefined {
		const { method, path } = request;
		const body = record(request.body);
		const match = /^\/api\/locations\/([^/]+)(?:\/(move|activate|deactivate))?$/.exec(path);
		if (!match) return undefined;
		const item = locations.find((candidate) => candidate.id === match[1]);
		const venue = item ? venueOf(item.venueId) : undefined;
		if (!item || !venue || !manages(actor, venue)) return notFound();
		const action = match[2];

		if (action === undefined && method === 'PUT') {
			if (body.version !== item.version) return stale(item.version);
			const violations = nameViolations(body.name);
			const capacity = body.capacity ?? null;
			if (
				capacity !== null &&
				(typeof capacity !== 'number' ||
					!Number.isInteger(capacity) ||
					capacity < 0 ||
					capacity > 1_000_000)
			) {
				violations.push({
					propertyPath: 'capacity',
					code: 'not_in_range',
					message: 'This value should be between 0 and 1000000.'
				});
			}
			const equipment = Array.isArray(body.equipment) ? body.equipment.map(record) : [];
			equipment.forEach((entry, index) => {
				if (typeof entry.name !== 'string' || entry.name.trim() === '') {
					violations.push({
						propertyPath: `equipment[${index}].name`,
						code: 'is_blank',
						message: 'This value should not be blank.'
					});
				}
			});
			if (violations.length > 0) return invalid(violations);
			item.name = String(body.name).trim();
			item.capacity = capacity as number | null;
			item.accessibilityNotes = optionalText(body.accessibilityNotes);
			item.equipment = equipment.map((entry) => ({
				name: String(entry.name).trim(),
				quantity: typeof entry.quantity === 'number' ? entry.quantity : 1
			}));
			item.version += 1;
			return ok(locationOut(item));
		}

		if (action === undefined && method === 'DELETE') {
			const family = [item, ...descendants(item.id)];
			const blockers: Blocker[] = [];
			let hiddenCount = 0;
			for (const member of family) {
				for (const placed of elements.filter((candidate) => candidate.locationId === member.id)) {
					const map = maps.find((candidate) => candidate.id === placed.mapId);
					blockers.push({
						code: 'map_element',
						objectType: 'map',
						objectId: map?.id ?? null,
						label: `${map?.name ?? ''} (${member.name})`
					});
				}
				const dependents = locationDependents.get(member.id);
				if (dependents) {
					blockers.push(...dependents.blockers);
					hiddenCount += dependents.hiddenCount;
				}
			}
			if (blockers.length > 0 || hiddenCount > 0) {
				return conflict('has_dependents', { blockers, hiddenCount });
			}
			const removed = new Set(family.map((member) => member.id));
			locations = locations.filter((candidate) => !removed.has(candidate.id));
			reindex(venue.id, item.parentId);
			return { status: 204 };
		}

		if (method !== 'POST') return undefined;
		if (body.version !== item.version) return stale(item.version);

		if (action === 'activate' || action === 'deactivate') {
			item.active = action === 'activate';
			item.version += 1;
			return ok(locationOut(item));
		}

		if (action === 'move') {
			const parentId = typeof body.parentId === 'string' ? body.parentId : null;
			if (!parentAllowed(venue.id, item.type, parentId)) {
				return invalid([
					{ propertyPath: 'parentId', code: 'invalid_parent', message: 'Invalid parent.' }
				]);
			}
			const previousParent = item.parentId;
			const siblings = children(venue.id, parentId).filter((sibling) => sibling.id !== item.id);
			const position = Math.max(0, Math.min(Number(body.position) || 0, siblings.length));
			siblings.splice(position, 0, item);
			item.parentId = parentId;
			siblings.forEach((sibling, index) => (sibling.position = index));
			if (previousParent !== parentId) reindex(venue.id, previousParent);
			item.version += 1;
			return ok(locationOut(item));
		}
		return undefined;
	}

	function handleMaps(request: SimRequest, actor: SimActor): SimResponse | undefined {
		const { method, path, query } = request;
		const body = record(request.body);
		const match =
			/^\/api\/maps\/([^/]+)(?:\/(elements|legend|view|move|duplicate|publish|unpublish|renumber))?$/.exec(
				path
			);
		if (!match) return undefined;
		const map = maps.find((candidate) => candidate.id === match[1]);
		const venue = map ? venueOf(map.venueId) : undefined;
		const action = match[2];
		if (!map || !venue) return notFound();

		// MAP_READ : gestionnaire, ou lecteur du lieu si le plan est publié (SEC-21).
		if ((action === 'legend' || action === 'view') && method === 'GET') {
			if (!manages(actor, venue) && !(map.published && reads(actor, venue))) return notFound();
			const placed = mapElements(map.id).map(viewElementOut);
			if (action === 'legend') {
				return list(
					placed.map((item) => ({
						number: item.number,
						elementId: item.id,
						locationId: item.locationId,
						fullName: item.fullName,
						type: item.type
					}))
				);
			}
			const { id, name, imageId, imageWidth, imageHeight } = mapOut(map);
			return ok({ id, name, imageId, imageWidth, imageHeight, elements: placed });
		}

		if (!manages(actor, venue)) return notFound();

		if (action === undefined) {
			if (method === 'GET') return ok(mapOut(map));
			if (method === 'PUT') {
				if (body.version !== map.version) return stale(map.version);
				const violations = nameViolations(body.name);
				const file = files.get(String(body.imageId));
				if (!file || file.venueId !== venue.id) {
					violations.push({
						propertyPath: 'imageId',
						code: 'invalid_file',
						message: 'Unknown file.'
					});
				}
				if (violations.length > 0) return invalid(violations);
				map.name = String(body.name).trim();
				map.imageId = String(body.imageId);
				map.subjectLocationId =
					typeof body.subjectLocationId === 'string' ? body.subjectLocationId : null;
				map.version += 1;
				return ok(mapOut(map));
			}
			if (method === 'DELETE') {
				const blockers = displayedMaps.get(map.id);
				if (blockers) return conflict('has_dependents', { blockers, hiddenCount: 0 });
				maps = maps.filter((candidate) => candidate !== map);
				elements = elements.filter((item) => item.mapId !== map.id);
				venueMaps(venue.id).forEach((item, index) => (item.position = index));
				return { status: 204 };
			}
		}

		if (action === 'elements' && method === 'GET') return list(mapElements(map.id).map(elementOut));
		if (action === 'elements' && method === 'POST') {
			const place = locations.find(
				(item) => item.id === body.locationId && item.venueId === venue.id
			);
			const violations = pointsViolations(body.shape, body.points);
			if (body.shape !== 'marker' && body.shape !== 'polygon') {
				violations.push({
					propertyPath: 'shape',
					code: 'invalid_choice',
					message: 'Invalid shape.'
				});
			}
			if (!place || !place.active) {
				violations.push({
					propertyPath: 'locationId',
					code: 'invalid_location',
					message: 'Unknown or inactive location.'
				});
			}
			if (violations.length > 0) return invalid(violations);
			const placed = mapElements(map.id);
			if (placed.length >= 500) return conflict('element_limit');
			if (placed.some((item) => item.locationId === body.locationId)) {
				return conflict('location_already_placed');
			}
			const created = element(
				map.id,
				String(body.locationId),
				smallestFree(map.id),
				body.shape as Element['shape'],
				(body.points as Point[]).map(({ x, y }) => ({ x, y }))
			);
			elements.push(created);
			return ok(elementOut(created), 201);
		}

		if (method !== 'POST') return undefined;

		if (action === 'duplicate') {
			const violations = nameViolations(body.name);
			if (violations.length > 0) return invalid(violations);
			const source = files.get(map.imageId);
			const imageId = newId();
			if (source) files.set(imageId, { ...source, id: imageId });
			const copy: VenueMap = {
				...map,
				id: newId(),
				name: String(body.name).trim(),
				imageId,
				published: false,
				position: venueMaps(venue.id).length,
				version: 1
			};
			maps.push(copy);
			for (const item of mapElements(map.id)) {
				elements.push({
					...item,
					id: newId(),
					mapId: copy.id,
					points: item.points.map((point) => ({ ...point })),
					version: 1
				});
			}
			return ok(mapOut(copy), 201);
		}

		if (body.version !== map.version) return stale(map.version);

		if (action === 'move') {
			const others = venueMaps(venue.id).filter((item) => item !== map);
			const position = Math.max(0, Math.min(Number(body.position) || 0, others.length));
			others.splice(position, 0, map);
			others.forEach((item, index) => (item.position = index));
			map.version += 1;
			return ok(mapOut(map));
		}
		if (action === 'publish') {
			map.published = true;
			map.version += 1;
			log(venue.id, 'map.published', actor, { name: map.name });
			return ok(mapOut(map));
		}
		if (action === 'unpublish') {
			const blockers = displayedMaps.get(map.id);
			if (blockers) return conflict('has_dependents', { blockers, hiddenCount: 0 });
			map.published = false;
			map.version += 1;
			log(venue.id, 'map.unpublished', actor, { name: map.name });
			return ok(mapOut(map));
		}
		if (action === 'renumber') {
			const dryRun = query.get('dryRun') === 'true';
			const plan = renumbering(map);
			const changes = plan
				.filter(({ element: item, newNumber }) => item.number !== newNumber)
				.map(({ element: item, newNumber }) => ({
					elementId: item.id,
					locationFullName: elementOut(item).locationFullName,
					oldNumber: item.number,
					newNumber
				}));
			if (!dryRun) {
				for (const { element: item, newNumber } of plan) {
					if (item.number === newNumber) continue;
					item.number = newNumber;
					item.version += 1;
				}
				if (changes.length > 0) map.version += 1;
			}
			return ok({ applied: !dryRun, changes });
		}
		return undefined;
	}

	function handleElements(request: SimRequest, actor: SimActor): SimResponse | undefined {
		const { method, path } = request;
		const body = record(request.body);
		const match = /^\/api\/map-elements\/([^/]+)(?:\/(number))?$/.exec(path);
		if (!match) return undefined;
		const item = elements.find((candidate) => candidate.id === match[1]);
		const map = item ? maps.find((candidate) => candidate.id === item.mapId) : undefined;
		const venue = map ? venueOf(map.venueId) : undefined;
		if (!item || !map || !venue || !manages(actor, venue)) return notFound();

		if (match[2] === undefined && method === 'DELETE') {
			elements = elements.filter((candidate) => candidate !== item);
			return { status: 204 };
		}
		if (match[2] === undefined && method === 'PUT') {
			if (body.version !== item.version) return stale(item.version);
			const violations = pointsViolations(item.shape, body.points);
			if (violations.length > 0) return invalid(violations);
			item.points = (body.points as Point[]).map(({ x, y }) => ({ x, y }));
			if (typeof body.labelHidden === 'boolean') item.labelHidden = body.labelHidden;
			item.version += 1;
			return ok(elementOut(item));
		}
		if (match[2] === 'number' && method === 'POST') {
			if (body.version !== item.version) return stale(item.version);
			const number = body.number;
			if (typeof number !== 'number' || !Number.isInteger(number) || number < 1 || number > 9999) {
				return invalid([
					{
						propertyPath: 'number',
						code: 'not_in_range',
						message: 'This value should be between 1 and 9999.'
					}
				]);
			}
			const owner = mapElements(map.id).find(
				(candidate) => candidate.number === number && candidate !== item
			);
			if (owner) {
				if (body.swap !== true) {
					return conflict('number_taken', {
						elementId: owner.id,
						number: owner.number,
						locationFullName: elementOut(owner).locationFullName
					});
				}
				owner.number = item.number;
				owner.version += 1;
			}
			if (item.number !== number) {
				item.number = number;
				item.version += 1;
			}
			return ok(elementOut(item));
		}
		return undefined;
	}

	function handleFiles(request: SimRequest, actor: SimActor): SimResponse | undefined {
		const match = /^\/api\/files\/([^/]+)$/.exec(request.path);
		if (!match || request.method !== 'GET') return undefined;
		const file = files.get(match[1] ?? '');
		const venue = file ? venueOf(file.venueId) : undefined;
		if (!file || !venue || !reads(actor, venue)) return notFound();
		return { status: 200, bytes: file.bytes, headers: { 'content-type': 'image/png' } };
	}

	const PREFIXES = [
		'/api/venues',
		'/api/organizable-venues',
		'/api/venue-managers/',
		'/api/venue-authorized-organizers/',
		'/api/locations/',
		'/api/maps/',
		'/api/map-elements/',
		'/api/files/',
		'/api/invitations'
	];

	return {
		/** Vrai si la simulation répond à ce chemin (sinon la requête part vers le vrai backend). */
		matches(path: string): boolean {
			if (/^\/api\/invitations\/(accept|preview)$/.test(path)) return false;
			return PREFIXES.some((prefix) =>
				prefix.endsWith('/')
					? path.startsWith(prefix)
					: path === prefix || path.startsWith(`${prefix}/`)
			);
		},
		handle(request: SimRequest, actor: SimActor | null): SimResponse {
			if (!actor) return problem(401);
			return (
				handleVenues(request, actor) ??
				handleMembers(request, actor) ??
				handleInvitations(request, actor) ??
				handleLocations(request, actor) ??
				handleMaps(request, actor) ??
				handleElements(request, actor) ??
				handleFiles(request, actor) ??
				notFound()
			);
		},
		/** Le compte vient de ressaisir son mot de passe (SEC-24). */
		markReauthenticated(): void {
			reauthenticatedAt = now();
		},
		/** Un autre gestionnaire modifie l'objet entre-temps : la prochaine écriture sera périmée. */
		touchElement(id: string): void {
			const item = elements.find((candidate) => candidate.id === id);
			if (item) item.version += 1;
		},
		/** Un autre gestionnaire donne ce numéro à l'élément, à l'insu de la page (`number_taken`). */
		setElementNumber(id: string, number: number): void {
			const item = elements.find((candidate) => candidate.id === id);
			if (!item) return;
			item.number = number;
			item.version += 1;
		},
		touchMap(id: string): void {
			const map = maps.find((candidate) => candidate.id === id);
			if (map) map.version += 1;
		},
		get venues(): readonly Venue[] {
			return venues;
		},
		get locations(): readonly Location[] {
			return locations;
		},
		get maps(): readonly VenueMap[] {
			return maps;
		},
		get elements(): readonly Element[] {
			return elements;
		},
		get invitations(): readonly Invitation[] {
			return invitations;
		}
	};
}
