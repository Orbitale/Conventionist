import Dashboard from 'carbon-icons-svelte/lib/Dashboard.svelte';
import type { ManageMenuItem } from './index.ts';

export default [
	{ label: 'nav.manage.home', route: '/manage', order: 0, icon: Dashboard, exact: true }
] satisfies ManageMenuItem[];
