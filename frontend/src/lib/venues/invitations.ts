/**
 * Types d'invitation du domaine « lieux » passés aux opérations génériques d'invitation
 * (`invite`, `listPendingInvitations`, `revokeInvitation` — chantier C1, FS ROL-04).
 *
 * HYPOTHÈSE : ces codes sont ceux que le chantier C2 donnera à ses `InvitationType::code()`
 * (`venue_manager` est cité par le socle ; `venue_authorized_organizer` est à confirmer).
 * C'est le SEUL endroit du frontend qui les connaît.
 */
export const VENUE_INVITATION_TYPES = {
	manager: 'venue_manager',
	organizer: 'venue_authorized_organizer'
} as const;

export type VenueMemberKind = keyof typeof VENUE_INVITATION_TYPES;
