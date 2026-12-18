import { adminPath, adminUrl, isAdminCrud, unlocalizedAdminPath } from './paths.ts';

/**
 * Backoffice menu, port of `DashboardController::configureMenuItems()`. When a section is built,
 * set `available: true` (its route must exist under `src/routes/[locale=locale]/admin/`).
 */
export interface AdminNavItem {
	/** Path without the locale prefix (`/admin/events`); see `itemHref` (ADM-001: `/{locale}/admin`). */
	href: string;
	/** Font Awesome classes, same icons as the legacy menu. */
	icon: string;
	/** i18n key. */
	label: string;
	adminOnly?: boolean;
	/** Only on the web target (D-4: no Users CRUD in the local targets). */
	webOnly?: boolean;
	available: boolean;
}

export interface AdminNavSection {
	/** i18n key, `null` for the top items. */
	title: string | null;
	adminOnly?: boolean;
	webOnly?: boolean;
	items: AdminNavItem[];
}

export const ADMIN_NAV: AdminNavSection[] = [
	{
		title: null,
		items: [
			{ href: '/admin', icon: 'fas fa-table-columns', label: 'labels.dashboard', available: true }
		]
	},
	{
		title: 'labels.convention_organisation',
		items: [
			{
				href: '/admin/events',
				icon: 'fas fa-calendar-days',
				label: 'labels.events',
				available: true
			},
			{
				href: '/admin/calendar',
				icon: 'fas fa-timeline',
				label: 'labels.calendar',
				available: true
			}
		]
	},
	{
		title: 'labels.venue_configurations',
		items: [
			{
				href: '/admin/venues',
				icon: 'fas fa-map-pin',
				label: 'labels.event_venues',
				available: true
			},
			{
				href: '/admin/floors',
				icon: 'fas fa-layer-group',
				label: 'labels.floors',
				available: true
			},
			{
				href: '/admin/rooms',
				icon: 'fas fa-person-shelter',
				label: 'labels.rooms',
				available: true
			},
			{
				href: '/admin/booths',
				icon: 'fas fa-person-booth',
				label: 'labels.booths',
				available: true
			}
		]
	},
	{
		title: 'labels.activities',
		items: [
			{
				href: '/admin/activities',
				icon: 'fas fa-dice-d20',
				label: 'labels.activities',
				available: true
			},
			{
				href: '/admin/time-slots',
				icon: 'fas fa-bars-staggered',
				label: 'labels.time_slots',
				available: true
			},
			{
				href: '/admin/scheduled-activities',
				icon: 'fas fa-diagram-predecessor',
				label: 'labels.scheduled_activities',
				available: true
			}
		]
	},
	{
		// Volunteer management (docs/VOLUNTEERS.md C.4).
		title: 'volunteering.title',
		items: [
			{
				href: '/admin/volunteering',
				icon: 'fas fa-people-group',
				label: 'volunteering.nav.planning',
				available: true
			},
			{
				href: '/admin/volunteers',
				icon: 'fas fa-hand-holding-heart',
				label: 'volunteering.nav.volunteers',
				available: true
			},
			{
				href: '/admin/volunteer-teams',
				icon: 'fas fa-users',
				label: 'volunteering.nav.teams',
				available: true
			},
			{
				href: '/admin/volunteer-posts',
				icon: 'fas fa-clipboard-list',
				label: 'volunteering.nav.posts',
				available: true
			},
			{
				href: '/admin/volunteer-shifts',
				icon: 'fas fa-clock',
				label: 'volunteering.nav.shifts',
				available: true
			}
		]
	},
	{
		title: 'labels.administration',
		adminOnly: true,
		webOnly: true,
		items: [
			{
				href: '/admin/users',
				icon: 'fas fa-user',
				label: 'labels.users',
				adminOnly: true,
				webOnly: true,
				available: true
			}
		]
	}
];

/**
 * The sections and items visible to a user: admin-only ones hidden from non-admins, web-only ones
 * hidden in the local targets (D-4).
 */
export function visibleNav(isAdmin: boolean, isWeb = true): AdminNavSection[] {
	const visible = (entry: { adminOnly?: boolean; webOnly?: boolean }) =>
		(isAdmin || !entry.adminOnly) && (isWeb || !entry.webOnly);
	return ADMIN_NAV.filter(visible)
		.map((section) => ({ ...section, items: section.items.filter(visible) }))
		.filter((section) => section.items.length > 0);
}

/**
 * URL of a menu item in a locale (ADM-001, SPEC D-5): `/fr/admin`, `/fr/admin/calendar`, and the
 * list operation of the cruds (`/fr/admin/events/list`, SvelteAdmin routes).
 */
export function itemHref(item: AdminNavItem, locale: string): string {
	const section = item.href.slice('/admin/'.length);
	return isAdminCrud(section)
		? adminUrl(locale, section, 'list')
		: adminPath(locale, item.href.slice('/admin'.length));
}

/** `pathname` is the full URL path (`/fr/admin/venues/abc/edit`). */
export function isActive(item: AdminNavItem, pathname: string): boolean {
	const path = unlocalizedAdminPath(pathname);
	if (path === null) {
		return false;
	}
	return item.href === '/admin'
		? path === '/admin'
		: path === item.href || path.startsWith(`${item.href}/`);
}
