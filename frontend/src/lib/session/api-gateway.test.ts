import { describe, expect, it } from 'vitest';
import { parseAccount } from './api-gateway.ts';
import { MOCK_ACCOUNTS, mockMeResponse } from './mock-accounts.ts';
import { can } from './rights.ts';

describe('lecture de GET /api/me (contrat réel)', () => {
	it('reprend l’adresse du titulaire, les rôles globaux stockés et les indicateurs', () => {
		const account = parseAccount({
			'@type': 'Me',
			id: '01a2adb1-6828-77ad-860f-f9797440838c',
			ownEmail: 'sam@exemple.invalid',
			displayName: 'Sam Superadmin',
			locale: 'fr',
			roles: ['ROLE_SUPER_ADMIN', 'ROLE_USER'],
			totpEnabled: true,
			totpSetupRequired: false,
			demoLocked: false,
			recentAuthUntil: '2026-12-25T15:03:34+00:00',
			version: 2,
			superAdmin: true,
			canCreateVenue: true,
			canCreateEvent: true,
			managesVenue: false,
			managesEvent: false,
			leadsTeam: false
		});

		expect(account).toMatchObject({
			email: 'sam@exemple.invalid',
			roles: ['ROLE_SUPER_ADMIN'],
			superAdmin: true,
			sessionExpiresAt: null
		});
		expect(can(account, 'instance')).toBe(true);
	});

	it('une réponse inattendue ne donne aucun droit', () => {
		expect(parseAccount(null)).toBeNull();
		expect(parseAccount({ displayName: 'Sans identifiant' })).toBeNull();

		const account = parseAccount({ id: 'x', roles: 'ROLE_SUPER_ADMIN', superAdmin: 'yes' });
		expect(account?.roles).toEqual([]);
		expect(can(account, 'instance')).toBe(false);
		expect(can(account, 'manage')).toBe(false);
		expect(can(account, 'account')).toBe(true);
	});

	it('un super-administrateur sans second facteur n’a pas l’espace d’instance (CPT-10)', () => {
		const account = parseAccount({
			...mockMeResponse(MOCK_ACCOUNTS.superAdmin),
			totpEnabled: false,
			totpSetupRequired: true,
			superAdmin: false
		});
		expect(account?.totpSetupRequired).toBe(true);
		expect(can(account, 'instance')).toBe(false);
	});

	it('les comptes simulés suivent la forme du contrat', () => {
		for (const mock of Object.values(MOCK_ACCOUNTS)) {
			expect(parseAccount(mockMeResponse(mock))).toEqual(mock);
		}
	});
});
