import { beforeAll, describe, expect, it, vi } from 'vitest';
import { setupI18n } from '#lib/i18n/index.ts';
import { ConflictError, ForbiddenError, ValidationError } from '#lib/api/errors.ts';
import { buildAgenda, conflictCount, isActive, overlaps } from './agenda.ts';
import { blockerPath, blockersOf } from './deletion.ts';
import { forForm, isReauthenticationCancelled, violationKey } from './errors.ts';
import { tokenFromPastedLink } from './link-input.ts';
import { allPages, PAGE_SIZE } from './pages.ts';
import { isEmail, passwordProblem } from './password.ts';
import type { MyAssignment, ScheduleItem } from './types.ts';
import { activeAssignments, isOpen, nextAssignment } from './volunteering.ts';
import { hasStarted, hours, isPast, when } from './when.ts';

const item = (
	id: string,
	from: string,
	to: string,
	kind = 'registration',
	status = 'confirmed'
): ScheduleItem =>
	({
		id,
		kind,
		status,
		title: id,
		startsAt: `${from}:00+01:00`,
		endsAt: `${to}:00+01:00`
	}) as ScheduleItem;
beforeAll(() => setupI18n('fr'));
const conflict = (problem: { code: string; blockers?: unknown }) =>
	new ConflictError(409, problem, problem.code);
const NOW = new Date('2027-03-06T08:00:00+01:00');

describe('programme personnel (CPT-07)', () => {
	it('réunit par jour, dans l’ordre, et signale les deux côtés d’un conflit', () => {
		const days = buildAgenda(
			[
				item('dimanche', '2027-03-07T10:00', '2027-03-07T11:00'),
				item('accueil', '2027-03-06T11:00', '2027-03-06T13:00', 'volunteering', 'assigned'),
				item('partie', '2027-03-06T10:00', '2027-03-06T12:00')
			],
			NOW
		);
		expect(days.map(({ day }) => day)).toEqual(['2027-03-06', '2027-03-07']);
		expect(
			days[0]?.entries.map((entry) => [entry.item.id, entry.conflicts.map(({ id }) => id)])
		).toEqual([
			['partie', ['accueil']],
			['accueil', ['partie']]
		]);
		expect(conflictCount(days)).toBe(1);
	});

	it('deux activités qui se suivent ne sont pas en conflit', () => {
		const a = item('a', '2027-03-06T10:00', '2027-03-06T12:00');
		const b = item('b', '2027-03-06T12:00', '2027-03-06T13:00');
		expect(overlaps(a, b)).toBe(false);
	});

	it('montre ce que les organisateurs ont annulé, sans conflit ; cache mes annulations et le passé', () => {
		const days = buildAgenda(
			[
				item('perdue', '2027-03-06T10:00', '2027-03-06T12:00', 'registration', 'cancelled'),
				item(
					'annulée',
					'2027-03-06T10:00',
					'2027-03-06T12:00',
					'registration',
					'cancelled_by_organizer'
				),
				item('gardée', '2027-03-06T10:00', '2027-03-06T12:00'),
				item('hier', '2027-03-05T10:00', '2027-03-05T12:00')
			],
			NOW
		);
		expect(days.flatMap(({ entries }) => entries.map((entry) => entry.item.id)).sort()).toEqual([
			'annulée',
			'gardée'
		]);
		expect(conflictCount(days)).toBe(0);
		expect(isActive({ status: 'resigned' })).toBe(false);
	});
});

describe('dates murales de l’évènement (RT-01)', () => {
	const period = {
		startsAt: '2027-03-06T23:30:00+09:00',
		endsAt: '2027-03-07T01:00:00+09:00'
	};
	it('ne dépendent pas du fuseau de l’appareil', () => {
		expect(hours(period)).toBe('23:30–01:00');
		expect(when(period, 'fr')).toMatch(/6 mars 2027, 23:30–01:00$/);
	});
	it('la comparaison se fait sur l’instant', () => {
		const during = new Date('2027-03-06T15:00:00Z');
		expect([hasStarted(period, during), isPast(period, during)]).toEqual([true, false]);
		expect(isPast(period, new Date('2027-03-06T16:00:00Z'))).toBe(true);
	});
});

describe('lien de candidature collé (BEN-04)', () => {
	const token = 'A'.repeat(43);
	it('lit le jeton du fragment, espaces compris', () => {
		expect(tokenFromPastedLink(` https://x.example/fr/link/volunteering#token=${token} `)).toBe(
			token
		);
	});
	it('refuse un lien sans jeton', () => {
		expect(tokenFromPastedLink('https://x.example/fr/link/volunteering')).toBeUndefined();
		expect(tokenFromPastedLink('')).toBeUndefined();
	});
});

describe('mot de passe et adresse', () => {
	it('compte les caractères, pas les unités UTF-16', () => {
		expect(passwordProblem('')).toBe('violation.passwordRequired');
		expect(passwordProblem('🎲'.repeat(11))).toBe('violation.passwordShort');
		expect(passwordProblem('🎲'.repeat(12))).toBeUndefined();
		expect(passwordProblem('a'.repeat(129))).toBe('violation.passwordLong');
	});
	it('reconnaît une adresse plausible', () => {
		expect([isEmail(' a@b.fr '), isEmail('a@b'), isEmail('a b@c.fr')]).toEqual([
			true,
			false,
			false
		]);
	});
});

describe('refus de l’API', () => {
	it('le code métier porté par le message l’emporte', () => {
		expect(violationKey({ code: 'x', message: 'password.compromised' })).toBe(
			'account.violation.passwordCompromised'
		);
		expect(violationKey({ code: 'inconnu', message: 'inconnu' })).toBeUndefined();
	});
	it('un formulaire reçoit un message, sans chemin de champ, pour un conflit', () => {
		const error = forForm(conflict({ code: 'proposals_closed' }));
		expect(error).toBeInstanceOf(ValidationError);
		expect((error as ValidationError).violations[0]?.propertyPath).toBe('');
	});
	it('fermer la confirmation du mot de passe n’est pas une erreur', () => {
		expect(
			isReauthenticationCancelled(new ForbiddenError(403, { code: 'reauthentication_required' }))
		).toBe(true);
		expect(isReauthenticationCancelled(new ForbiddenError(403, { code: 'demo_locked' }))).toBe(
			false
		);
	});
});

describe('suppression bloquée (CPT-06)', () => {
	it('donne chaque blocage et la page où le lever', () => {
		const blockers = blockersOf(
			conflict({
				code: 'has_dependents',
				blockers: [
					{ code: 'last_manager', objectType: 'Event', objectId: 'e1', label: 'Festival' },
					{ code: 'last_host', objectType: 'activity', objectId: 'a1', label: 'Partie' },
					{ code: 'sole_team_lead', objectType: 'team', objectId: 't1', label: 'Accueil' }
				]
			})
		);
		expect(blockers?.map(blockerPath)).toEqual([
			'/manage/events/e1',
			'/account/activities/a1',
			undefined
		]);
	});
	it('un autre conflit n’est pas un blocage', () => {
		expect(blockersOf(conflict({ code: 'invalid_state' }))).toBeUndefined();
		expect(blockersOf(new Error('réseau'))).toBeUndefined();
	});
});

describe('missions bénévoles', () => {
	const assignment = (id: string, day: string, status = 'assigned') =>
		({
			id,
			status,
			startsAt: `${day}T10:00:00+01:00`,
			endsAt: `${day}T12:00:00+01:00`
		}) as MyAssignment;
	const assignments = [
		assignment('c', '2027-03-08'),
		assignment('a', '2027-03-05', 'done'),
		assignment('x', '2027-03-06', 'resigned'),
		assignment('b', '2027-03-07')
	];
	it('trie, écarte les désistements et trouve la prochaine', () => {
		expect(activeAssignments({ assignments }).map(({ id }) => id)).toEqual(['a', 'b', 'c']);
		expect(nextAssignment({ assignments }, NOW)?.id).toBe('b');
	});
	it('une candidature refusée ou d’un évènement retiré ne se modifie plus', () => {
		expect(isOpen({ status: 'accepted', eventAvailable: true })).toBe(true);
		expect(isOpen({ status: 'accepted', eventAvailable: false })).toBe(false);
		expect(isOpen({ status: 'declined', eventAvailable: true })).toBe(false);
	});
});

describe('allPages()', () => {
	it('enchaîne les pages jusqu’au total', async () => {
		const read = vi.fn(async ({ page }: { page: number }) => ({
			member: Array.from({ length: page === 1 ? PAGE_SIZE : 5 }, (_, index) => index),
			totalItems: PAGE_SIZE + 5
		}));
		expect(await allPages(read)).toHaveLength(PAGE_SIZE + 5);
		expect(read).toHaveBeenCalledTimes(2);
	});
	it('s’arrête même si le total annoncé n’est jamais atteint', async () => {
		const read = vi.fn(async () => ({ member: [], totalItems: 10 }));
		await allPages(read);
		expect(read).toHaveBeenCalledTimes(1);
	});
});
