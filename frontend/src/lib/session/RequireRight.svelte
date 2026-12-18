<script lang="ts">
	/**
	 * Garde d'une page de l'organisation : affiche « accès refusé » si le compte n'a pas le droit
	 * (FS CPT-09). À poser autour du contenu d'une page dont le droit est plus précis que l'accès
	 * à la zone : `<RequireRight right="instance">`, `<RequireRight right={`event:${id}`}>`.
	 */
	import type { Snippet } from 'svelte';
	import AccessDenied from './AccessDenied.svelte';
	import type { Right } from './rights.ts';
	import { session } from './session.svelte.ts';

	let { right, children }: { right: Right; children: Snippet } = $props();
</script>

{#if session.can(right)}
	{@render children()}
{:else}
	<AccessDenied />
{/if}
