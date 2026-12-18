<script lang="ts">
	/** Neutralise les commandes d'un évènement archivé (FS EVT-11) : `fieldset` natif désactivé. */
	import type { Snippet } from 'svelte';
	import { useEvent } from './workspace.svelte.ts';

	let { children }: { children: Snippet } = $props();
	const workspace = useEvent();
</script>

<fieldset disabled={workspace.readonly}>{@render children()}</fieldset>

<style>
	fieldset {
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
</style>
