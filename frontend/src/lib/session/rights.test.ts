import { describe, expect, it } from 'vitest';
import { MOCK_ACCOUNTS, MOCK_EVENT_ID, MOCK_TEAM_ID, MOCK_VENUE_ID } from './mock-accounts.ts';
import { can, needsTotpSetup, type Right } from './rights.ts';

const { participant, admin, superAdmin, venueManager, eventManager, teamLead } = MOCK_ACCOUNTS;

describe('droits effectifs (FS §3.1)', () => {
	it('un visiteur anonyme n’a aucun droit', () => {
		for (const right of ['account', 'manage', 'instance', 'venues.create'] as Right[]) {
			expect(can(null, right)).toBe(false);
		}
	});

	it('un participant a son espace, pas l’organisation', () => {
		expect(can(participant, 'account')).toBe(true);
		expect(can(participant, 'manage')).toBe(false);
		expect(can(participant, 'instance')).toBe(false);
		expect(can(participant, `event:${MOCK_EVENT_ID}`)).toBe(false);
	});

	it('AD peut créer, mais n’a aucun droit sur les objets des autres (ROL-01)', () => {
		expect(can(admin, 'manage')).toBe(true);
		expect(can(admin, 'venues.create')).toBe(true);
		expect(can(admin, 'events.create')).toBe(true);
		expect(can(admin, 'instance')).toBe(false);
		expect(can(admin, `venue:${MOCK_VENUE_ID}`)).toBe(false);
		expect(can(admin, `event:${MOCK_EVENT_ID}`)).toBe(false);
	});

	it('un droit contextuel ne vaut que pour son objet', () => {
		expect(can(eventManager, 'manage')).toBe(true);
		expect(can(eventManager, 'events')).toBe(true);
		expect(can(eventManager, 'venues')).toBe(false);
		expect(can(eventManager, `event:${MOCK_EVENT_ID}`)).toBe(true);
		expect(can(eventManager, `venue:${MOCK_VENUE_ID}`)).toBe(false);
		expect(can(eventManager, `team:${MOCK_TEAM_ID}`)).toBe(false);
		expect(can(eventManager, 'events.create')).toBe(false);

		expect(can(venueManager, `venue:${MOCK_VENUE_ID}`)).toBe(true);
		expect(can(venueManager, `event:${MOCK_EVENT_ID}`)).toBe(false);

		expect(can(teamLead, 'manage')).toBe(true);
		expect(can(teamLead, `team:${MOCK_TEAM_ID}`)).toBe(true);
		expect(can(teamLead, `event:${MOCK_EVENT_ID}`)).toBe(false);
	});

	it('l’API ne liste pas les objets gérés : le droit sur un objet est celui du genre d’objet', () => {
		// `GET /api/me` ne porte que des indicateurs ; la lecture de l'objet tranche (404 sinon).
		expect(can(eventManager, 'event:autre')).toBe(true);
		expect(can(venueManager, 'venue:autre')).toBe(true);
		expect(can(teamLead, 'team:autre')).toBe(true);
	});

	it('SA agit comme gestionnaire de tout (ROL-06)', () => {
		expect(can(superAdmin, 'instance')).toBe(true);
		expect(can(superAdmin, 'manage')).toBe(true);
		expect(can(superAdmin, 'event:nimporte')).toBe(true);
		expect(can(superAdmin, 'venue:nimporte')).toBe(true);
	});

	it('un SA sans second facteur doit l’activer (CPT-10)', () => {
		expect(needsTotpSetup(superAdmin)).toBe(false);
		const withoutTotp = {
			...superAdmin,
			totpEnabled: false,
			totpSetupRequired: true,
			superAdmin: false
		};
		expect(needsTotpSetup(withoutTotp)).toBe(true);
		// Sans second facteur : l'organisation reste ouverte, l'instance et les objets d'autrui non.
		expect(can(withoutTotp, 'instance')).toBe(false);
		expect(can(withoutTotp, 'manage')).toBe(true);
		expect(can(withoutTotp, 'event:nimporte')).toBe(false);
		expect(needsTotpSetup(admin)).toBe(false);
		expect(needsTotpSetup(null)).toBe(false);
	});
});
