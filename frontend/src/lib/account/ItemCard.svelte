<script lang="ts">
	/**
	 * Un objet d'une liste personnelle : titre (lien vers son détail), états, précisions, actions.
	 * Le titre est un vrai titre : un lecteur d'écran saute d'un objet à l'autre. Niveau 3 sous une
	 * rubrique (`Section`), niveau 2 quand la liste suit directement le titre de la page (A11Y-02).
	 */
	import type { Snippet } from 'svelte';
	import AppLink from '#lib/ui/AppLink.svelte';

	let {
		title,
		to = undefined,
		tags = undefined,
		children = undefined,
		actions = undefined,
		accent = false,
		headingLevel = 3,
		testid = undefined,
		id = undefined
	}: {
		title: string;
		/** Chemin du détail, sans langue. */
		to?: string;
		tags?: Snippet;
		children?: Snippet;
		actions?: Snippet;
		/** Demande l'attention de la personne. */
		accent?: boolean;
		headingLevel?: 2 | 3;
		testid?: string;
		/** Identifiant de l'objet, pour les tests. */
		id?: string;
	} = $props();
</script>

<article class={{ accent }} data-testid={testid} data-id={id}>
	<div class="body">
		<div class="title">
			<svelte:element this={`h${headingLevel}`} class="heading">
				{#if to}<AppLink {to} class="bx--link">{title}</AppLink>{:else}{title}{/if}
			</svelte:element>
			{#if tags}<div class="tags">{@render tags()}</div>{/if}
		</div>
		{@render children?.()}
	</div>
	{#if actions}<div class="actions">{@render actions()}</div>{/if}
</article>

<style>
	article {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 1rem;
		align-items: center;
		justify-content: space-between;
		min-width: 0;
		padding: 1rem;
		border-inline-start: 4px solid transparent;
		background: var(--cds-layer, #f4f4f4);
	}
	.accent {
		border-color: var(--cds-support-warning, #f1c21b);
	}
	.body {
		flex: 1 1 16rem;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.title {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 0.75rem;
		align-items: center;
	}
	.heading {
		margin: 0;
		font-size: 1rem;
		font-weight: 600;
		line-height: 1.5;
	}
	.heading :global(a) {
		display: inline-block;
		min-height: 1.5rem;
		font-size: inherit;
		text-decoration: underline;
	}
	.tags,
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	.body :global(p) {
		margin: 0.25rem 0 0;
		font-size: 0.875rem;
		line-height: 1.4;
	}
	.body :global(.meta) {
		color: var(--cds-text-secondary, #525252);
	}
</style>
