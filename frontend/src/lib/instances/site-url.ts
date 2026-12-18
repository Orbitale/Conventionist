import { isTauri } from './platform.ts';
import { instances } from './instances.svelte.ts';

/**
 * Adresse du SITE de l'instance, sans `/` final : l'origine de la page dans le navigateur, l'adresse
 * de l'instance active dans l'application (dont les pages, embarquées, n'ont pas d'adresse publique).
 */
export function siteUrl(): string {
	if (!isTauri()) return location.origin;
	const base = instances.active?.baseUrl;
	// `URL` retire le port par défaut, que la coquille écrit toujours.
	return base ? new URL(base).href.replace(/\/+$/, '') : '';
}
