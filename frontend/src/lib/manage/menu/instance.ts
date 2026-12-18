/** Menu de l'organisation : espace « Instance », réservé au super-administrateur (FS §4.2). */
import Enterprise from 'carbon-icons-svelte/lib/Enterprise.svelte';
import Catalog from 'carbon-icons-svelte/lib/Catalog.svelte';
import EventSchedule from 'carbon-icons-svelte/lib/EventSchedule.svelte';
import Settings from 'carbon-icons-svelte/lib/Settings.svelte';
import UserMultiple from 'carbon-icons-svelte/lib/UserMultiple.svelte';
import type { ManageMenuItem } from './index.ts';

export default [
	{
		label: 'instance.menu.settings',
		route: '/manage/instance/settings',
		right: 'instance',
		order: 900,
		icon: Settings
	},
	{
		label: 'instance.menu.users',
		route: '/manage/instance/users',
		right: 'instance',
		order: 910,
		icon: UserMultiple
	},
	{
		label: 'instance.menu.venues',
		route: '/manage/instance/venues',
		right: 'instance',
		order: 912,
		icon: Enterprise
	},
	{
		label: 'instance.menu.events',
		route: '/manage/instance/events',
		right: 'instance',
		order: 914,
		icon: EventSchedule
	},
	{
		label: 'instance.menu.audit',
		route: '/manage/instance/audit',
		right: 'instance',
		order: 920,
		icon: Catalog
	}
] satisfies ManageMenuItem[];
