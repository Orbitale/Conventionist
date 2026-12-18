import type { ManageMenuItem } from '../index.ts';

/** Bénévolat (40) et badges (50) sont ajoutés par leurs propres fragments. */
export default [
	{ label: 'events.tabs.dashboard', route: '/', order: 0, exact: true },
	{ label: 'events.tabs.schedule', route: '/schedule', order: 10 },
	{ label: 'events.tabs.proposals', route: '/proposals', order: 20 },
	{ label: 'events.tabs.registrations', route: '/registrations', order: 30 },
	{ label: 'events.tabs.settings', route: '/settings', order: 90 }
] satisfies ManageMenuItem[];
