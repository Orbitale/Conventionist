<script lang="ts">
	/** Tous les lieux de l'instance (FS INST-06). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listMyVenues } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { VenueForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import SupervisionList from '#lib/instance/SupervisionList.svelte';
	import type { Supervised } from '#lib/instance/supervision.ts';
	import Page from '#lib/ui/Page.svelte';

	const query = createQuery(async (): Promise<Supervised[]> => {
		const venues = await fetchAll<VenueForManagerJsonld>((page) =>
			api(listMyVenues({ ...page, all: true }))
		);
		return venues.map((venue) => ({
			id: venue.id,
			name: venue.name,
			details: [
				venue.city ?? venue.address,
				$_('venues.list.events', { values: { count: venue.eventCount } })
			],
			activeManagers: venue.activeManagerCount ?? 0,
			to: `/manage/venues/${venue.id}`,
			managersTo: `/manage/venues/${venue.id}/managers`
		}));
	});
</script>

<Page
	title={$_('instance.menu.venues')}
	subtitle={$_('instance.supervision.venuesIntro')}
	breadcrumb={[
		{ label: $_('instance.title'), to: '/manage/instance' },
		{ label: $_('instance.menu.venues') }
	]}
>
	<SupervisionList {query} emptyTitle={$_('instance.supervision.emptyVenues')} />
</Page>
