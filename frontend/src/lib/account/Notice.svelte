<script lang="ts">
	/** Message permanent d'une page, avec une suite possible (lien, bouton). */
	import type { Snippet } from 'svelte';

	let {
		title,
		tone = 'info',
		children = undefined,
		testid = undefined
	}: {
		title: string;
		tone?: 'info' | 'success' | 'warning' | 'error';
		children?: Snippet;
		testid?: string;
	} = $props();
</script>

<div class={['notice', tone]} data-testid={testid}>
	<p class="title">{title}</p>
	{@render children?.()}
</div>

<style>
	.notice {
		max-width: 52rem;
		margin-block: 0 1.5rem;
		padding: 0.875rem 1rem;
		border-inline-start: 4px solid var(--cds-support-info, #0043ce);
		background: var(--cds-layer, #f4f4f4);
		overflow-wrap: anywhere;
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
	.notice :global(p) {
		margin: 0.25rem 0 0;
	}
	.notice .title {
		margin: 0;
		font-weight: 600;
	}
	.notice :global(ul) {
		margin: 0.5rem 0 0 1.25rem;
		list-style: disc;
	}
	.notice :global(.bx--btn) {
		margin-top: 0.75rem;
	}
</style>
