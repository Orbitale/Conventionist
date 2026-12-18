import Building from 'carbon-icons-svelte/lib/Building.svelte';
import type { ManageMenuItem } from './index.ts';

export default [
	{ label: 'venues.menu', route: '/manage/venues', right: 'venues', order: 20, icon: Building }
] satisfies ManageMenuItem[];
