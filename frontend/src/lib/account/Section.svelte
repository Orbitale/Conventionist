<script lang="ts">
	/** Rubrique titrée d'une page de « Mon espace ». */
	import type { Snippet } from 'svelte';

	let {
		title,
		intro = undefined,
		actions = undefined,
		children,
		testid = undefined
	}: {
		title: string;
		intro?: string;
		actions?: Snippet;
		children: Snippet;
		testid?: string;
	} = $props();

	const uid = $props.id();
</script>

<section aria-labelledby={`${uid}-title`} data-testid={testid}>
	<div class="head">
		<h2 id={`${uid}-title`}>{title}</h2>
		{#if actions}<div class="actions">{@render actions()}</div>{/if}
	</div>
	{#if intro}<p class="intro">{intro}</p>{/if}
	{@render children()}
</section>

<style>
	section {
		max-width: 52rem;
		margin-block: 0 2.5rem;
	}
	.head {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		margin-bottom: 0.75rem;
	}
	h2 {
		margin: 0;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	.intro {
		max-width: 44rem;
		margin-bottom: 0.75rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
