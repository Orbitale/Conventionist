import Calendar from 'carbon-icons-svelte/lib/Calendar.svelte';
import type { ManageMenuItem } from './index.ts';

export default [
	{ label: 'events.menu', route: '/manage/events', right: 'events', order: 10, icon: Calendar }
] satisfies ManageMenuItem[];
