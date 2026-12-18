/**
 * Navigation secondaire d'un évènement : les pages d'un même onglet. Les onglets eux-mêmes sont
 * des fragments (`src/lib/manage/menu/event-tabs/*.ts`).
 */
export type SectionPage = { path: string; label: string };

export const EVENT_SECTIONS = {
	schedule: [
		{ path: '/schedule', label: 'schedule.nav.planning' },
		{ path: '/schedule/activities', label: 'schedule.nav.activities' }
	],
	proposals: [
		{ path: '/proposals', label: 'proposals.nav.queue' },
		{ path: '/proposals/requests', label: 'proposals.nav.requests' }
	],
	registrations: [
		{ path: '/registrations', label: 'registrations.nav.sessions' },
		{ path: '/registrations/people', label: 'registrations.nav.people' }
	],
	settings: [
		{ path: '/settings', label: 'events.nav.info' },
		{ path: '/settings/openings', label: 'events.nav.openings' },
		{ path: '/settings/dates', label: 'events.nav.dates' },
		{ path: '/settings/maps', label: 'events.nav.maps' },
		{ path: '/settings/managers', label: 'events.nav.managers' },
		{ path: '/settings/publication', label: 'events.nav.publication' },
		{ path: '/settings/journal', label: 'events.nav.journal' }
	]
} as const satisfies Record<string, SectionPage[]>;

export type EventSection = keyof typeof EVENT_SECTIONS;

/** Page de la section qui correspond au chemin : la plus précise (`/settings/dates` avant `/settings`). */
export function currentSectionPage(
	pages: readonly SectionPage[],
	path: string
): string | undefined {
	return pages
		.filter((page) => path === page.path || path.startsWith(`${page.path}/`))
		.sort((a, b) => b.path.length - a.path.length)[0]?.path;
}
