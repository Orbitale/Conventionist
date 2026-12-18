/**
 * Menu de l'organisation (docs/ARCHITECTURE.md §6.2) : chaque chantier exporte un fragment
 * `src/lib/manage/menu/<chantier>.ts` (`export default [...] satisfies ManageMenuItem[]`), agrégé
 * ici par glob et filtré selon les droits du compte (FS CPT-09).
 *
 * Même principe pour les onglets d'un évènement : `src/lib/manage/menu/event-tabs/<chantier>.ts`,
 * dont les routes sont relatives à l'évènement (`/schedule` → `/manage/events/{id}/schedule`).
 */
import type { Right } from '#lib/session/rights.ts';
import { visibleNav, type NavItem } from '#lib/ui/shell/nav.ts';

export type ManageMenuItem = NavItem;

const fragments = import.meta.glob<ManageMenuItem[]>(['./*.ts', '!./index.ts', '!./*.test.ts'], {
	eager: true,
	import: 'default'
});

const tabFragments = import.meta.glob<ManageMenuItem[]>(
	['./event-tabs/*.ts', '!./event-tabs/*.test.ts'],
	{ eager: true, import: 'default' }
);

/** Entrées du menu visibles par le compte ; sans `can`, toutes les entrées. */
export function manageMenu(can: (right: Right) => boolean = () => true): ManageMenuItem[] {
	return visibleNav(Object.values(fragments).flat(), can);
}

/**
 * Onglets d'un évènement visibles par le compte. Un onglet sans `right` exige d'être gestionnaire
 * de CET évènement ; `right` peut valoir `'events'` pour un onglet ouvert aux responsables d'équipe.
 */
export function eventTabs(
	eventId: string,
	can: (right: Right) => boolean = () => true
): ManageMenuItem[] {
	const tabs = Object.values(tabFragments)
		.flat()
		.map((tab) => ({
			...tab,
			right: tab.right ?? (`event:${eventId}` as Right),
			route: `/manage/events/${eventId}${tab.route === '/' ? '' : tab.route}`
		}));
	return visibleNav(tabs, can);
}
