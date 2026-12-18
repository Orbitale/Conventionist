import { error } from '@sveltejs/kit';

export async function load() {
	// L'import est DANS la condition : une constante fausse le retire de la construction.
	if (__KIT_PAGE__) return { KitPage: (await import('#lib/ui/kit/KitPage.svelte')).default };
	error(404);
}
