<script lang="ts">
	/** Souhaits et plages proposées par les bénévoles, à traiter (FS BENO-05). */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { setParams } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchShifts, fetchWishes } from '#lib/volunteers/api.ts';
	import Segmented from '#lib/volunteers/Segmented.svelte';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';
	import WishRow from '#lib/volunteers/WishRow.svelte';

	const STATUSES = ['pending', 'accepted', 'declined'] as const;
	const workspace = useEvent();
	const status = $derived(
		STATUSES.find((name) => name === page.url.searchParams.get('status')) ?? 'pending'
	);
	const query = createQuery(async () => {
		const id = workspace.id;
		const [wishes, shifts] = await Promise.all([fetchWishes(id, { status }), fetchShifts(id)]);
		return {
			wishes: wishes.sort((a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt)),
			shifts
		};
	});
</script>

<VolunteersPage title={$_('volunteers.wishes.title')}>
	<p class="intro">{$_('volunteers.wishes.intro')}</p>
	<div class="filter">
		<Segmented
			label={$_('volunteers.people.status')}
			options={STATUSES.map((name) => ({
				value: name,
				label: $_(`volunteers.status.wish.${name}`)
			}))}
			value={status}
			onchange={(next) => void setParams({ status: next === 'pending' ? undefined : next })}
		/>
	</div>
	<QueryView
		{query}
		isEmpty={(data) => data.wishes.length === 0}
		emptyTitle={$_(`volunteers.wishes.empty.${status}`)}
	>
		{#snippet children(data)}
			<ReadOnly>
				<ul data-testid="wishes">
					{#each data.wishes as wish (wish.id)}
						<WishRow {wish} shifts={data.shifts} onchange={() => query.reload()} />
					{/each}
				</ul>
			</ReadOnly>
		{/snippet}
	</QueryView>
</VolunteersPage>

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
	ul {
		max-width: 60rem;
		margin: 1rem 0 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		list-style: none;
	}
	.filter {
		margin-bottom: 1rem;
	}
</style>
