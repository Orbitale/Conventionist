/**
 * Contrôleur de liste branché sur le routeur SvelteKit : l'état est lu dans `page.url` (réactif)
 * et chaque changement est une navigation qui remplace l'entrée d'historique… sauf le changement
 * de page, qui en ajoute une (le bouton Retour revient à la page précédente de la liste).
 *
 *     const list = useListState({ filters: ['status'], sortable: ['name'] });
 *     const venues = createQuery(() => api(listVenues(list.apiParams())));
 */
import { goto } from '$app/navigation';
import { page } from '$app/state';
import { createListState, type ListDefinition, type ListState } from './list-query.ts';

export function useListState(definition: ListDefinition = {}): ListState {
	let previousPage = 1;
	return createListState(definition, {
		url: () => page.url,
		navigate: (search) => {
			const target = page.url.pathname + search + page.url.hash;
			const nextPage = Number(/[?&]page=(\d+)/.exec(search)?.[1] ?? '1');
			const pageChanged = nextPage !== previousPage;
			previousPage = nextPage;
			// eslint-disable-next-line svelte/no-navigation-without-resolve -- même page, autres paramètres
			void goto(target, { replace: !pageChanged, reset: false });
		}
	});
}
