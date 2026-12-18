import Application from 'carbon-icons-svelte/lib/Application.svelte';
import { isTauri } from '#lib/instances/platform.ts';
import type { ManageMenuItem } from './index.ts';

/** Application seulement (FS MOB-03) : changer d'instance depuis l'organisation. */
export default (isTauri()
	? [{ label: 'mobile.nav.instances', route: '/instances', order: 990, icon: Application }]
	: []) satisfies ManageMenuItem[];
