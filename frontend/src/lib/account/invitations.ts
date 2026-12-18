/** Où mène un rôle accepté par invitation (FS ROL-04, CPT-07). */
const TARGETS: Record<string, string> = {
	venue_manager: '/manage/venues',
	venue_authorized_organizer: '/manage',
	event_manager: '/manage',
	team_lead: '/manage',
	co_host: '/account/activities',
	guest_host: '/account/activities'
};

export function invitationTarget(type: string): string {
	return TARGETS[type] ?? '/account';
}
