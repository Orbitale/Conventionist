import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import {
	ConflictError,
	ForbiddenError,
	NotFoundError,
	errorFromResponse
} from '#lib/api/errors.ts';
import {
	ACTION_FAMILIES,
	actionLabel,
	auditListParams,
	dataSummary,
	dayStart,
	isUuid,
	shortId
} from './audit.ts';
import { setupI18n } from '#lib/i18n/index.ts';
import { accountStatus, globalRoles, superAdminBlockers, userListParams } from './users.ts';

/** Codes littéraux passés à `AuditLogger::log()`, à ses relais et au contrôle du mot de passe, lus dans les sources PHP. */
function auditCodes(directory: string): string[] {
	const codes = new Set<string>();
	for (const entry of readdirSync(directory, { recursive: true, encoding: 'utf8' })) {
		if (!entry.endsWith('.php')) continue;
		const source = readFileSync(join(directory, entry), 'utf8');
		for (const [call] of source.matchAll(
			/(?:->log|->logFailure|credentials->check\w*|[aA]udit\w*->\w+)\([^;]*/g
		)) {
			for (const [, code] of call.matchAll(/'([a-z_]+(?:\.[a-z_]+){1,2})'/g)) {
				if (code) codes.add(code);
			}
		}
	}
	return [...codes].sort();
}

describe('liste des utilisateurs (INST-03)', () => {
	it('convertit les filtres de l’URL en paramètres typés', () => {
		expect(
			userListParams({
				page: 2,
				itemsPerPage: 50,
				q: '  durand ',
				role: 'ROLE_ADMIN',
				verified: 'false',
				disabled: 'true'
			})
		).toEqual({
			page: 2,
			itemsPerPage: 50,
			q: 'durand',
			role: 'ROLE_ADMIN',
			verified: false,
			disabled: true
		});
	});

	it('ignore une valeur inconnue plutôt que de provoquer un refus de l’API', () => {
		expect(
			userListParams({ page: 1, itemsPerPage: 30, role: 'ROLE_ROOT', verified: 'oui' })
		).toEqual({ page: 1, itemsPerPage: 30 });
		expect(userListParams({ page: 1, itemsPerPage: 30, role: 'none' }).role).toBe('none');
	});

	it('état d’un compte : désactivé l’emporte sur non vérifié', () => {
		expect(accountStatus({ verified: true, disabled: false })).toBe('active');
		expect(accountStatus({ verified: false, disabled: false })).toBe('unverified');
		expect(accountStatus({ verified: false, disabled: true })).toBe('disabled');
	});

	it('ne garde que les rôles globaux stockés', () => {
		expect(globalRoles({ roles: ['ROLE_USER', 'ROLE_SUPER_ADMIN', 'ROLE_ADMIN'] })).toEqual([
			'ROLE_ADMIN',
			'ROLE_SUPER_ADMIN'
		]);
		expect(globalRoles({ roles: ['ROLE_USER'] })).toEqual([]);
	});

	it('super-administrateur : compte vérifié, actif, second facteur actif (ROL-05)', () => {
		expect(superAdminBlockers({ verified: true, disabled: false, totpEnabled: true })).toEqual([]);
		expect(superAdminBlockers({ verified: false, disabled: true, totpEnabled: false })).toEqual([
			'unverified',
			'disabled',
			'totp'
		]);
	});
});

describe('journal d’audit (INST-07)', () => {
	it('la période est en jours entiers, bornes comprises', () => {
		const params = auditListParams({
			page: 1,
			itemsPerPage: 30,
			from: '2027-03-01',
			to: '2027-03-27'
		});
		expect(Date.parse(params.from ?? '')).toBe(new Date(2027, 2, 1).getTime());
		// Borne de fin exclue par l'API : début du lendemain.
		expect(Date.parse(params.to ?? '')).toBe(new Date(2027, 2, 28).getTime());
	});

	it('ignore une date, une action ou un acteur mal formés', () => {
		expect(
			auditListParams({
				page: 3,
				itemsPerPage: 100,
				from: '2027-02-31',
				to: 'hier',
				action: 'Auth; DROP',
				actor: 'pas-un-uuid'
			})
		).toEqual({ page: 3, itemsPerPage: 100 });
		expect(dayStart('2027-13-01')).toBeUndefined();
	});

	it('transmet l’action (code ou famille) et l’acteur', () => {
		const actor = '0195c3a0-0000-7000-8000-0000000000a3';
		expect(auditListParams({ page: 1, itemsPerPage: 30, action: 'auth.', actor })).toEqual({
			page: 1,
			itemsPerPage: 30,
			action: 'auth.',
			actor
		});
		expect(isUuid(actor)).toBe(true);
		expect(isUuid('')).toBe(false);
	});

	it('clés de libellé d’une action et d’une famille', () => {
		setupI18n('fr');
		expect(actionLabel('account.role_granted')).toBe('Rôle donné');
		expect(actionLabel('auth.')).toBe('Connexions');
		expect(actionLabel('futur.code_inconnu')).toBe('Autre action');
	});

	it('nomme chaque action et chaque famille que le backend enregistre', () => {
		const codes = auditCodes(fileURLToPath(new URL('../../../../backend/src', import.meta.url)));
		expect(codes).toContain('venue.map.published');
		expect(codes).toContain('auth.login_failed');
		setupI18n('fr');
		expect(codes.filter((code) => actionLabel(code) === 'Autre action')).toEqual([]);
		const families = new Set(codes.map((code) => `${code.slice(0, code.indexOf('.'))}.`));
		expect([...families].sort()).toEqual([...ACTION_FAMILIES].sort());
		expect(ACTION_FAMILIES.filter((family) => actionLabel(family) === 'Autre action')).toEqual([]);
	});

	it('met à plat les données d’une entrée', () => {
		expect(dataSummary({ role: 'ROLE_ADMIN', fields: ['name', 'contactEmail'], n: 2 })).toEqual([
			['role', 'ROLE_ADMIN'],
			['fields', 'name, contactEmail'],
			['n', '2']
		]);
		// L'API sérialise des données vides en tableau.
		expect(dataSummary([])).toEqual([]);
		expect(dataSummary(null)).toEqual([]);
	});

	it('abrège un identifiant', () => {
		expect(shortId('0195c3a0-0000-7000-8000-0000000000a3')).toBe('0195c3a0…00a3');
		expect(shortId('court')).toBe('court');
	});
});

describe('types d’erreur attendus par les pages d’instance', () => {
	it('409 last_super_admin est un conflit porteur de son code', () => {
		const error = errorFromResponse(409, { code: 'last_super_admin' });
		expect(error).toBeInstanceOf(ConflictError);
		expect(error.code).toBe('last_super_admin');
	});

	it('403 totp_setup_required et 404 gardent leur type', () => {
		expect(errorFromResponse(403, { code: 'totp_setup_required' })).toBeInstanceOf(ForbiddenError);
		expect(errorFromResponse(404, { code: 'not_found' })).toBeInstanceOf(NotFoundError);
	});
});
