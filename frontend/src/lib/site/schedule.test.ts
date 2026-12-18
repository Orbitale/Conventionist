import { describe, expect, it } from 'vitest';
import {
	addDays,
	audiencesOf,
	countFilters,
	crossesMidnight,
	dayOf,
	defaultDay,
	durationMinutes,
	excerptOf,
	filterSessions,
	groupByDay,
	groupByTime,
	NO_FILTERS,
	nowAndNext,
	readFilters,
	sessionState,
	timeOf,
	withDescendants,
	writeFilters
} from './schedule.ts';
import type { PublicSession } from './types.ts';

const PARIS = 'Europe/Paris';

function session(overrides: Partial<PublicSession> = {}): PublicSession {
	return {
		'@id': '/api/public/sessions/s',
		'@type': 'PublicSession',
		id: 's',
		eventSlug: 'festival',
		title: 'Séance',
		activityType: 'other',
		hosts: [],
		startsAt: '2027-03-06T10:00:00+01:00',
		endsAt: '2027-03-06T11:00:00+01:00',
		locationId: 'hall',
		locationFullName: 'Rez-de-chaussée › Hall',
		locationType: 'room',
		access: 'registration',
		registrationsOpen: true,
		full: false,
		maxGroupSize: 10,
		status: 'planned',
		...overrides
	};
}

describe('jours et heures dans le fuseau de l’évènement', () => {
	it('un instant tombe le jour de l’évènement, pas celui de l’appareil ni d’UTC', () => {
		expect(dayOf('2027-03-05T23:30:00Z', PARIS)).toBe('2027-03-06');
		expect(dayOf('2027-03-05T23:30:00Z', 'America/New_York')).toBe('2027-03-05');
		expect(timeOf('2027-03-05T23:30:00Z', PARIS)).toBe('00:30');
	});

	it('ajoute des jours sans se tromper aux changements de mois et d’heure', () => {
		expect(addDays('2027-02-28', 1)).toBe('2027-03-01');
		expect(addDays('2027-03-28', -1)).toBe('2027-03-27');
	});
});

describe('jour affiché par défaut (PUB-03)', () => {
	const days = ['2027-03-05', '2027-03-06', '2027-03-07'];
	const at = (iso: string, requested?: string) => defaultDay(days, new Date(iso), PARIS, requested);

	it('premier jour avant, jour courant pendant, dernier jour après', () => {
		expect(at('2027-01-01T12:00:00Z')).toBe('2027-03-05');
		expect(at('2027-03-06T09:00:00Z')).toBe('2027-03-06');
		expect(at('2027-04-01T12:00:00Z')).toBe('2027-03-07');
	});

	it('change de jour à minuit dans le fuseau de l’évènement', () => {
		expect(at('2027-03-05T22:59:00Z')).toBe('2027-03-05');
		expect(at('2027-03-05T23:01:00Z')).toBe('2027-03-06');
	});

	it('respecte le jour demandé dans l’URL, ignore un jour inconnu', () => {
		expect(at('2027-03-05T09:00:00Z', '2027-03-07')).toBe('2027-03-07');
		expect(at('2027-03-05T09:00:00Z', '2031-01-01')).toBe('2027-03-05');
	});

	it('jour sans programme au milieu : le prochain ; aucun jour : rien', () => {
		expect(defaultDay(['2027-03-05', '2027-03-07'], new Date('2027-03-06T10:00:00Z'), PARIS)).toBe(
			'2027-03-07'
		);
		expect(defaultDay([], new Date(), PARIS)).toBeUndefined();
	});
});

describe('découpage', () => {
	const night = session({
		id: 'night',
		title: 'Nocturne',
		startsAt: '2027-03-05T22:00:00+01:00',
		endsAt: '2027-03-06T01:00:00+01:00'
	});

	it('une séance qui passe minuit reste au jour où elle commence', () => {
		const groups = groupByDay([session({ id: 'morning' }), night], PARIS);
		expect(groups.map(({ key, sessions }) => [key, sessions.map(({ id }) => id)])).toEqual([
			['2027-03-05', ['night']],
			['2027-03-06', ['morning']]
		]);
		expect(crossesMidnight(night, PARIS)).toBe(true);
		expect(durationMinutes(night)).toBe(180);
	});

	it('finir à minuit pile n’est pas passer minuit', () => {
		expect(crossesMidnight({ ...night, endsAt: '2027-03-06T00:00:00+01:00' }, PARIS)).toBe(false);
	});

	it('regroupe par heure de début, dans l’ordre', () => {
		const groups = groupByTime(
			[
				session({ id: 'c', startsAt: '2027-03-06T14:00:00+01:00' }),
				session({ id: 'b', title: 'B' }),
				session({ id: 'a', title: 'A' })
			],
			PARIS
		);
		expect(groups.map(({ key, sessions }) => [key, sessions.map(({ id }) => id)])).toEqual([
			['10:00', ['a', 'b']],
			['14:00', ['c']]
		]);
	});

	it('la durée est réelle lors du passage à l’heure d’été', () => {
		expect(
			durationMinutes({
				startsAt: '2027-03-28T01:00:00+01:00',
				endsAt: '2027-03-28T04:00:00+02:00'
			})
		).toBe(120);
	});
});

describe('en ce moment et à suivre (PUB-07)', () => {
	const sessions = [
		session({
			id: 'past',
			startsAt: '2027-03-06T08:00:00+01:00',
			endsAt: '2027-03-06T10:00:00+01:00'
		}),
		session({
			id: 'now',
			startsAt: '2027-03-06T10:00:00+01:00',
			endsAt: '2027-03-06T12:00:00+01:00'
		}),
		session({ id: 'cancelled', status: 'cancelled', endsAt: '2027-03-06T12:00:00+01:00' }),
		session({
			id: 'next-1',
			title: 'A',
			startsAt: '2027-03-06T14:00:00+01:00',
			endsAt: '2027-03-06T15:00:00+01:00'
		}),
		session({
			id: 'next-2',
			title: 'B',
			startsAt: '2027-03-06T14:00:00+01:00',
			endsAt: '2027-03-06T15:00:00+01:00'
		}),
		session({
			id: 'later',
			startsAt: '2027-03-06T16:00:00+01:00',
			endsAt: '2027-03-06T17:00:00+01:00'
		})
	];
	const ids = (iso: string) => {
		const result = nowAndNext(sessions, new Date(iso));
		return [result.now.map(({ id }) => id), result.next.map(({ id }) => id)];
	};

	it('bornes : le début compte, la fin ne compte plus, les annulées jamais', () => {
		expect(ids('2027-03-06T10:00:00+01:00')).toEqual([['now'], ['next-1', 'next-2']]);
		expect(ids('2027-03-06T12:00:00+01:00')).toEqual([[], ['next-1', 'next-2']]);
		expect(ids('2027-03-06T18:00:00+01:00')).toEqual([[], []]);
	});
});

describe('extrait du programme (PUB-02)', () => {
	const at = (hour: string) => `2027-03-06T${hour}:00+01:00`;
	const day = [
		session({ id: 'c', startsAt: at('16:00'), endsAt: at('17:00') }),
		session({ id: 'a', startsAt: at('10:00'), endsAt: at('11:00') }),
		session({ id: 'b', startsAt: at('14:00'), endsAt: at('15:00') })
	];
	const ids = (now: string, count: number) =>
		excerptOf(day, new Date(at(now)), count).map(({ id }) => id);

	it('montre d’abord ce qui est en cours ou à venir, dans l’ordre', () => {
		expect(ids('08:00', 2)).toEqual(['a', 'b']);
		expect(ids('14:30', 2)).toEqual(['b', 'c']);
	});
	it('revient au début du jour quand tout est passé', () => {
		expect(ids('20:00', 2)).toEqual(['a', 'b']);
	});
});

describe('état d’une séance', () => {
	const before = new Date('2027-03-01T10:00:00Z');
	it.each([
		['open', {}, before],
		['full', { full: true }, before],
		['closed', { registrationsOpen: false }, before],
		['free', { access: 'free', registrationsOpen: false }, before],
		['cancelled', { status: 'cancelled', full: true }, before],
		['ongoing', {}, new Date('2027-03-06T10:30:00+01:00')],
		['free', { access: 'free' }, new Date('2027-03-06T10:30:00+01:00')],
		['finished', {}, new Date('2027-03-06T11:00:00+01:00')]
	] as const)('%s', (expected, overrides, now) => {
		expect(sessionState(session(overrides as Partial<PublicSession>), now)).toBe(expected);
	});
});

describe('filtres (PUB-04)', () => {
	const locations = [
		{ id: 'floor' },
		{ id: 'hall', parentId: 'floor' },
		{ id: 'booth', parentId: 'hall' },
		{ id: 'other' }
	];
	const sessions = [
		session({ id: 'a', title: 'Écrire des mondes', activityType: 'talk', audience: 'Adultes' }),
		session({ id: 'b', title: 'Démo', locationId: 'booth', full: true, hosts: ['Éditions Zoé'] }),
		session({
			id: 'c',
			title: 'Concert',
			access: 'free',
			locationId: 'other',
			audience: 'Tout public'
		}),
		session({ id: 'd', title: 'Annulée', status: 'cancelled' })
	];
	const ids = (filters: Partial<typeof NO_FILTERS>) =>
		filterSessions(sessions, { ...NO_FILTERS, ...filters }, locations).map(({ id }) => id);

	it('sans filtre, tout reste, annulées comprises', () => {
		expect(ids({})).toEqual(['a', 'b', 'c', 'd']);
	});

	it('type, public, recherche sans accents (titre et animation)', () => {
		expect(ids({ type: 'talk' })).toEqual(['a']);
		expect(ids({ audience: 'Tout public' })).toEqual(['c']);
		expect(ids({ search: 'ecrire MONDES' })).toEqual(['a']);
		expect(ids({ search: 'zoe' })).toEqual(['b']);
	});

	it('un emplacement comprend ses sous-emplacements', () => {
		expect([...withDescendants(locations, 'floor')]).toEqual(['floor', 'hall', 'booth']);
		expect(ids({ locationId: 'floor' })).toEqual(['a', 'b', 'd']);
	});

	it('places disponibles : ni complètes ni annulées, entrée libre comprise', () => {
		expect(ids({ available: true })).toEqual(['a', 'c']);
	});

	it('aller-retour par l’URL ; valeurs inconnues ignorées', () => {
		const filters = {
			search: 'jeu & co',
			type: 'talk',
			audience: 'Dès 8 ans',
			locationId: 'hall',
			available: true
		};
		const query = writeFilters('2027-03-06', filters);
		expect(new URLSearchParams(query).get('day')).toBe('2027-03-06');
		expect(readFilters(new URLSearchParams(query))).toEqual(filters);
		expect(countFilters(filters)).toBe(5);
		expect(writeFilters(undefined, NO_FILTERS)).toBe('');
		expect(readFilters(new URLSearchParams('type=hack&available=oui'))).toEqual(NO_FILTERS);
	});

	it('liste les publics cités, sans doublon ni vide', () => {
		expect(audiencesOf([...sessions, session({ audience: ' ' })])).toEqual([
			'Adultes',
			'Tout public'
		]);
	});
});
