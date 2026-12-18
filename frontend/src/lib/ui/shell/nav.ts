/**
 * Entrées de navigation déclarées par fragments (docs/ARCHITECTURE.md §6.2) : menu de
 * l'organisation (`src/lib/manage/menu/<chantier>.ts`), « Mon espace »
 * (`src/lib/account/nav/<chantier>.ts`), onglets d'un évènement
 * (`src/lib/manage/menu/event-tabs/<chantier>.ts`).
 */
import type { Component } from 'svelte';
import type { Right } from '#lib/session/rights.ts';

export type NavItem = {
	/** Clé de traduction du libellé. */
	label: string;
	/** Chemin sous `/{locale}`, par exemple `/manage/venues`. */
	route: string;
	/**
	 * Droit requis pour voir l'entrée (FS CPT-09 : aucun lien vers une action impossible).
	 * Absent = visible par tout compte ayant accès à la zone.
	 */
	right?: Right;
	/** Ordre d'affichage, croissant. */
	order: number;
	/** Icône Carbon (`carbon-icons-svelte/lib/…`). */
	// eslint-disable-next-line @typescript-eslint/no-explicit-any
	icon?: Component<any>;
	/** L'entrée n'est active que sur ce chemin exact (accueil d'une zone). */
	exact?: boolean;
};

/** Trie et filtre des entrées selon les droits du compte. */
export function visibleNav<T extends NavItem>(items: T[], can: (right: Right) => boolean): T[] {
	return items
		.filter((item) => item.right === undefined || can(item.right))
		.sort((a, b) => a.order - b.order || a.route.localeCompare(b.route));
}

/** L'entrée désigne-t-elle la page courante (`path` sans préfixe de langue) ? */
export function isActive(item: Pick<NavItem, 'route' | 'exact'>, path: string): boolean {
	if (item.exact) return path === item.route;
	return path === item.route || path.startsWith(`${item.route}/`);
}

/** Parmi plusieurs entrées, celle qui correspond le plus précisément à la page courante. */
export function activeRoute(items: NavItem[], path: string): string | undefined {
	return items
		.filter((item) => isActive(item, path))
		.sort((a, b) => b.route.length - a.route.length)[0]?.route;
}

/** Lien d'une coquille (`Shell`) : libellé déjà traduit, `href` complet. */
export type ShellLink = {
	label: string;
	/** `href` complet (déjà préfixé par la langue, ou externe). */
	href: string;
	current?: boolean;
};

/** URL de la page courante telle que la donne `$app/state` (lecture seule). */
export type PageUrl = Pick<URL, 'pathname' | 'search' | 'hash' | 'href'>;
