<script lang="ts">
	/** Lien interne qui a l'apparence d'un bouton Carbon (cible ≥ 44 px, texte centré). */
	import type { Snippet } from 'svelte';
	import AppLink from '#lib/ui/AppLink.svelte';

	let {
		to,
		children,
		kind = 'primary',
		testid = undefined
	}: {
		to: string;
		children: Snippet;
		kind?: 'primary' | 'secondary' | 'tertiary';
		testid?: string;
	} = $props();
</script>

<span class="link-button">
	<AppLink {to} class={`bx--btn bx--btn--${kind}`} data-testid={testid}>
		{@render children()}
	</AppLink>
</span>

<style>
	.link-button {
		display: inline-flex;
		max-width: 100%;
	}
	.link-button :global(.bx--btn) {
		min-height: 3rem;
		max-width: 100%;
		padding-inline: 1rem;
		align-items: center;
		white-space: normal;
	}
</style>
