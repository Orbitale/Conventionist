<script lang="ts">
	/** Encadré titré du site public. `focus` : prend le focus à son apparition (résultat d'un envoi). */
	import type { Snippet } from 'svelte';

	let {
		title,
		children,
		tone = 'neutral',
		focus = false,
		testid = undefined
	}: {
		title: string;
		children: Snippet;
		tone?: 'neutral' | 'success' | 'warning' | 'error';
		focus?: boolean;
		testid?: string;
	} = $props();

	let heading = $state<HTMLElement>();
	$effect(() => {
		if (focus) heading?.focus();
	});
</script>

<section class={['panel', tone]} data-testid={testid}>
	<!-- svelte-ignore a11y_no_noninteractive_tabindex (toujours -1 : cible de focus programmée) -->
	<h2 bind:this={heading} tabindex={focus ? -1 : undefined}>{title}</h2>
	{@render children()}
</section>

<style>
	.panel {
		max-width: 44rem;
		margin-block: 1rem;
		padding: 1rem;
		border-inline-start: 4px solid var(--cds-border-strong, #8d8d8d);
		background: var(--cds-layer, #f4f4f4);
	}
	.success {
		border-color: var(--cds-support-success, #198038);
	}
	.warning {
		border-color: var(--cds-support-warning, #f1c21b);
	}
	.error {
		border-color: var(--cds-support-error, #da1e28);
	}
	h2 {
		margin: 0 0 0.5rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	h2:focus {
		outline: none;
	}
	.panel :global(p) {
		margin: 0 0 0.75rem;
	}
	.panel :global(p:last-child) {
		margin-bottom: 0;
	}
</style>
