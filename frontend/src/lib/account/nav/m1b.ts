import { isTauri } from '#lib/instances/platform.ts';
import type { NavItem } from '#lib/ui/shell/nav.ts';

/** Application seulement (FS MOB-03) : changer d'instance depuis « Mon espace ». */
export default (isTauri()
	? [{ label: 'mobile.nav.instances', route: '/instances', order: 990 }]
	: []) satisfies NavItem[];
