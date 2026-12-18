/**
 * Comptes simulés, un par rôle de FS §3.1 : utilisés par les simulations de l'API (tests de
 * composants, fixtures Playwright, développement sans backend). Aucune de ces données n'existe
 * côté serveur. Fichier sans dépendance d'exécution : importable depuis Node comme depuis le
 * navigateur.
 */
import type { Account } from './types.ts';

export const MOCK_PASSWORD = 'Simulation-mot-de-passe-1';
export const MOCK_TOTP = '123456';

export const MOCK_EVENT_ID = '0195c3a0-0000-7000-8000-00000000e001';
export const MOCK_VENUE_ID = '0195c3a0-0000-7000-8000-00000000f001';
export const MOCK_TEAM_ID = '0195c3a0-0000-7000-8000-00000000d001';

function account(suffix: string, displayName: string, overrides: Partial<Account> = {}): Account {
	return {
		id: `0195c3a0-0000-7000-8000-0000000000${suffix}`,
		displayName,
		email: `${suffix}@simulation.invalid`,
		locale: 'fr',
		roles: [],
		totpEnabled: false,
		totpSetupRequired: false,
		demoLocked: false,
		superAdmin: false,
		canCreateVenue: false,
		canCreateEvent: false,
		managesVenue: false,
		managesEvent: false,
		leadsTeam: false,
		sessionExpiresAt: null,
		...overrides
	};
}

export const MOCK_ACCOUNTS = {
	/** PA : compte sans aucun rôle d'organisation. */
	participant: account('a1', 'Paule Participante'),
	/** AD : peut créer des lieux et des évènements. */
	admin: account('a2', 'Adèle Administratrice', {
		roles: ['ROLE_ADMIN'],
		canCreateVenue: true,
		canCreateEvent: true
	}),
	/** SA avec second facteur actif. */
	superAdmin: account('a3', 'Sam Superadmin', {
		roles: ['ROLE_SUPER_ADMIN'],
		totpEnabled: true,
		superAdmin: true,
		canCreateVenue: true,
		canCreateEvent: true
	}),
	/** GL : gestionnaire d'un lieu. */
	venueManager: account('a4', 'Gaël Gestionnaire de lieu', { managesVenue: true }),
	/** GE : gestionnaire d'un évènement. */
	eventManager: account('a5', 'Élise Gestionnaire d’évènement', { managesEvent: true }),
	/** RE : responsable d'une équipe bénévole. */
	teamLead: account('a6', 'Rémi Responsable d’équipe', { leadsTeam: true }),
	/** Compte anglophone : redirection de langue selon le compte (FS PUB-11). */
	englishSpeaker: account('a7', 'Emma English', { locale: 'en' })
} as const satisfies Record<string, Account>;

export type MockRole = keyof typeof MOCK_ACCOUNTS;

export function mockAccountByEmail(email: string): Account | undefined {
	return Object.values(MOCK_ACCOUNTS).find((candidate) => candidate.email === email);
}

/** Corps de `GET /api/me` pour un compte simulé, dans la forme du contrat (`MeJsonld`). */
export function mockMeResponse(account: Account): Record<string, unknown> {
	const { email, roles, sessionExpiresAt: _expiry, ...rest } = account;
	void _expiry;
	return {
		'@id': '/api/me',
		'@type': 'Me',
		...rest,
		ownEmail: email,
		roles: ['ROLE_USER', ...roles],
		recentAuthUntil: null,
		version: 1
	};
}
