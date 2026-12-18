import type { NavItem } from '#lib/ui/shell/nav.ts';

/** Rubriques de « Mon espace » : une par usage (FS §1.3, CPT-07). */
export default [
	{ label: 'account.nav.activities', route: '/account/activities', order: 10 },
	{ label: 'account.nav.registrations', route: '/account/registrations', order: 20 },
	{ label: 'account.nav.volunteering', route: '/account/volunteering', order: 30 },
	{ label: 'account.nav.invitations', route: '/account/invitations', order: 40 },
	{ label: 'account.nav.settings', route: '/account/settings', order: 50 }
] satisfies NavItem[];
