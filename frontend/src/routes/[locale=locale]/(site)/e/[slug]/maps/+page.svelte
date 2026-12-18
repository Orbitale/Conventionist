<script lang="ts">
	/** Plans de l'évènement (FS PUB-02, PLAN-12) : visibles même avant la publication du programme. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listPublicEventMaps } from '#lib/api/generated/endpoints/venue/venue.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { getEventContext } from '#lib/site/event-context.ts';
	import EventMaps from '#lib/site/EventMaps.svelte';
	import type { PublicMap } from '#lib/site/types.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const context = getEventContext();
	const event = $derived(context.event);
	const base = $derived(`/e/${event.slug}`);

	const maps = createQuery(async () => {
		const data = await api(listPublicEventMaps(event.slug));
		return collection<Pick<PublicMap, 'id' | 'name'>>(data).member;
	});
</script>

<Page
	title={$_('site.maps.title')}
	subtitle={event.name}
	breadcrumb={[
		{ label: $_('site.home.title'), to: '/' },
		{ label: event.name, to: base },
		{ label: $_('site.nav.maps') }
	]}
>
	<QueryView
		query={maps}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('site.maps.empty')}
		emptyText={$_('site.maps.emptyText')}
	>
		{#snippet children(list)}
			<EventMaps {event} maps={list} path={`${base}/maps`} />
		{/snippet}
	</QueryView>
</Page>
