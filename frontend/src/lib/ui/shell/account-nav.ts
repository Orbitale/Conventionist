/**
 * Navigation « Mon espace » : chaque chantier exporte un fragment
 * `src/lib/account/nav/<chantier>.ts` (`export default [...] satisfies NavItem[]`), agrégé ici.
 */
import type { NavItem } from './nav.ts';

const fragments = import.meta.glob<NavItem[]>(['../../account/nav/*.ts', '!**/*.test.ts'], {
	eager: true,
	import: 'default'
});

/** Entrées du socle : l'accueil de « Mon espace » (FS CPT-07). */
const builtIn: NavItem[] = [
	{ label: 'nav.account.home', route: '/account', order: 0, exact: true }
];

export function accountNav(): NavItem[] {
	return [...builtIn, ...Object.values(fragments).flat()];
}
