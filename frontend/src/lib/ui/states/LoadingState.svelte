<script lang="ts">
	/** État de chargement explicite (FS RT-05), annoncé aux lecteurs d'écran. */
	import { InlineLoading } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';

	let { label = undefined }: { label?: string } = $props();
</script>

<div class="loading-state" data-testid="loading-state">
	<InlineLoading description={label ?? $_('ui.states.loading')} />
</div>

<style>
	.loading-state {
		padding-block: 1rem;
	}
</style>
