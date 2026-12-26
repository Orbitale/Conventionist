<script lang="ts">
	/**
	 * Redirige vers l'URL préfixée par la langue, calculée par `+page.ts` (FS PUB-11). La redirection
	 * se fait ici et non dans `load` : SvelteKit y interdit la lecture de l'ancre (`url.hash`).
	 */
	import { goto } from '$app/navigation';
	import { page } from '$app/state';

	let { data } = $props();

	$effect(() => {
		// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin déjà localisé
		void goto(data.target + page.url.hash, { replace: true });
	});
</script>
