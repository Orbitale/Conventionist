<script lang="ts">
	/**
	 * Garde de routes des espaces connectés (FS CPT-02, CPT-09).
	 *
	 * - session inconnue : chargement ;
	 * - visiteur anonyme : redirection vers la connexion, avec retour à la page demandée ;
	 * - droit insuffisant : page « accès refusé » ;
	 * - `open` : la route est ouverte aux anonymes (connexion, création de compte…).
	 *
	 * Ce n'est qu'un confort d'interface : l'API refuse de toute façon ce qui n'est pas permis.
	 */
	import type { Snippet } from 'svelte';
	import LoadingState from '#lib/ui/states/LoadingState.svelte';
	import AccessDenied from './AccessDenied.svelte';
	import { loginPath } from './return-path.ts';
	import type { Right } from './rights.ts';
	import { session } from './session.svelte.ts';

	let {
		require,
		locale,
		url,
		navigate,
		open = false,
		children
	}: {
		require: Right;
		locale: string;
		url: Pick<URL, 'pathname' | 'search' | 'hash'>;
		/** Navigation interne (SvelteKit `goto`), injectée par la mise en page. */
		navigate: (href: string) => void | Promise<void>;
		open?: boolean;
		children: Snippet;
	} = $props();

	const anonymous = $derived(!open && session.status === 'anonymous');

	$effect(() => {
		if (anonymous) void navigate(loginPath(locale, url.pathname + url.search + url.hash));
	});
</script>

{#if open}
	{@render children()}
{:else if session.status !== 'authenticated'}
	<LoadingState />
{:else if !session.can(require)}
	<AccessDenied />
{:else}
	{@render children()}
{/if}
