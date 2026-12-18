<script lang="ts">
	/** État vide explicite (FS RT-05) : dit qu'il n'y a rien, et propose la suite. */
	import type { Snippet } from 'svelte';

	let {
		title,
		text = undefined,
		actions = undefined
	}: { title: string; text?: string; actions?: Snippet } = $props();
</script>

<div class="empty-state" data-testid="empty-state">
	<p class="title">{title}</p>
	{#if text}<p>{text}</p>{/if}
	{#if actions}<div class="actions">{@render actions()}</div>{/if}
</div>

<style>
	.empty-state {
		padding: 2rem 1rem;
		border: 1px dashed var(--cds-border-strong, #8d8d8d);
		text-align: center;
	}
	.title {
		margin-block: 0 0.25rem;
		font-size: 1.125rem;
		font-weight: 600;
	}
	p {
		margin: 0;
	}
	.actions {
		margin-top: 1rem;
	}
</style>
