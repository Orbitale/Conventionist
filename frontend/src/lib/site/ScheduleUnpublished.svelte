<script lang="ts">
	/** Message clair tant que le programme n'est pas publié. */
	import { _ } from 'svelte-i18n';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import LinkButton from './LinkButton.svelte';
	import type { PublicEvent } from './types.ts';

	let { event }: { event: PublicEvent } = $props();
</script>

<EmptyState title={$_('site.schedule.unpublished')} text={$_('site.schedule.unpublishedText')}>
	{#snippet actions()}
		<LinkButton to={`/e/${event.slug}`} kind="tertiary">{$_('site.event.back')}</LinkButton>
	{/snippet}
</EmptyState>
