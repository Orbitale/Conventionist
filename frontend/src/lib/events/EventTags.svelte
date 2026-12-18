<script lang="ts">
	/** États d'un évènement, en toutes lettres (jamais par la seule couleur, FS A11Y-03). */
	import { Tag } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';

	let {
		event
	}: {
		event: {
			status: 'draft' | 'published' | 'archived';
			schedulePublished: boolean;
			finished?: boolean;
		};
	} = $props();

	const COLORS = { draft: 'gray', published: 'green', archived: 'purple' } as const;
</script>

<span class="tags" data-testid="event-tags">
	<Tag type={COLORS[event.status]}>{$_(`events.status.${event.status}`)}</Tag>
	{#if event.finished}<Tag type="cool-gray">{$_('events.status.finished')}</Tag>{/if}
	{#if event.status !== 'archived'}
		<Tag type={event.schedulePublished ? 'green' : 'gray'}>
			{$_(
				event.schedulePublished ? 'events.status.scheduleOnline' : 'events.status.scheduleOffline'
			)}
		</Tag>
	{/if}
</span>

<style>
	.tags {
		display: inline-flex;
		flex-wrap: wrap;
		gap: 0.25rem;
	}
	.tags :global(.bx--tag) {
		margin-inline: 0;
	}
</style>
