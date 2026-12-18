<script lang="ts">
	/**
	 * Mes lieux (FS LIEU-01) : une carte par lieu géré — nom, ville, nombre d'emplacements et
	 * d'évènements accueillis. La création est réservée aux comptes qui en ont le droit (AD, SA).
	 */
	import Add from 'carbon-icons-svelte/lib/Add.svelte';
	import { _ } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { listMyVenues } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { VenueForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { localizePath } from '#lib/i18n/index.ts';
	import RequireRight from '#lib/session/RequireRight.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import VenueCards from '#lib/venues/VenueCards.svelte';

	const venues = createQuery(() => api(listMyVenues({ itemsPerPage: 100 })));
	const canCreate = $derived(session.can('venues.create'));

	function create() {
		// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin préfixé par la langue
		void goto(localizePath(page.params.locale ?? 'fr', '/manage/venues/new'));
	}
</script>

<RequireRight right="venues">
	<Page title={$_('venues.list.title')} breadcrumb={[{ label: $_('venues.list.title') }]}>
		{#snippet actions()}
			{#if canCreate}
				<ActionButton icon={Add} onclick={create} testid="venue-create">
					{$_('venues.list.create')}
				</ActionButton>
			{/if}
		{/snippet}

		<QueryView
			query={venues}
			isEmpty={(data) => collection(data).member.length === 0}
			emptyTitle={$_('venues.list.emptyTitle')}
			emptyText={canCreate ? $_('venues.list.emptyCreate') : $_('venues.list.emptyText')}
		>
			{#snippet children(data)}
				<VenueCards venues={collection<VenueForManagerJsonld>(data).member} />
			{/snippet}
		</QueryView>
	</Page>
</RequireRight>
