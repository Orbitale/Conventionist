<script lang="ts">
	/** Accueil du site public : évènements à venir, puis passés (FS PUB-01). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listPublicEvents } from '#lib/api/generated/endpoints/event/event.ts';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import EventCard from '#lib/site/EventCard.svelte';
	import type { PublicEventSummary } from '#lib/site/types.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { collection, distinct } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const STEP = 12;
	let upcomingCount = $state(STEP);
	let pastCount = $state(STEP);

	/** L'API sert 100 évènements par page au plus : au-delà, plusieurs pages sont réunies. */
	const MAX_PAGE = 100;
	const read = async (period: 'upcoming' | 'past', count: number) => {
		const itemsPerPage = Math.min(count, MAX_PAGE);
		const pages = await Promise.all(
			Array.from({ length: Math.ceil(count / MAX_PAGE) }, async (_unused, index) =>
				collection<PublicEventSummary>(
					await api(listPublicEvents({ period, itemsPerPage, page: index + 1 }))
				)
			)
		);
		return {
			member: distinct(pages.flatMap(({ member }) => member)),
			totalItems: pages[0]?.totalItems ?? 0
		};
	};
	const upcoming = createQuery(() => read('upcoming', upcomingCount));
	const past = createQuery(() => read('past', pastCount));
</script>

<Page title={instance.info?.name ?? $_('common.appName')} subtitle={$_('site.home.subtitle')}>
	<section aria-labelledby="upcoming">
		<h2 id="upcoming">{$_('site.home.upcoming')}</h2>
		<QueryView
			query={upcoming}
			isEmpty={(events) => events.member.length === 0}
			emptyTitle={$_('site.home.empty')}
			emptyText={$_('site.home.emptyText')}
		>
			{#snippet children(events)}
				<ul class="events" data-testid="upcoming-events">
					{#each events.member as event (event.id)}<EventCard {event} />{/each}
				</ul>
				{#if events.member.length < events.totalItems}
					<ActionButton
						kind="tertiary"
						write={false}
						loading={upcoming.loading}
						onclick={() => (upcomingCount += STEP)}
					>
						{$_('site.home.more')}
					</ActionButton>
				{/if}
			{/snippet}
		</QueryView>
	</section>

	{#if past.data && past.data.member.length > 0}
		<section aria-labelledby="past">
			<h2 id="past">{$_('site.home.past')}</h2>
			<ul class="events" data-testid="past-events">
				{#each past.data.member as event (event.id)}<EventCard {event} />{/each}
			</ul>
			{#if past.data.member.length < past.data.totalItems}
				<ActionButton
					kind="tertiary"
					write={false}
					loading={past.loading}
					onclick={() => (pastCount += STEP)}
				>
					{$_('site.home.more')}
				</ActionButton>
			{/if}
		</section>
	{/if}

	<p class="recover">
		{$_('site.home.registered')}
		<AppLink to="/registrations" class="bx--link">{$_('site.home.recover')}</AppLink>
	</p>
</Page>

<style>
	section {
		margin-bottom: 2.5rem;
	}
	h2 {
		margin: 0 0 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.events {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(100%, 20rem), 1fr));
		gap: 1rem;
		margin-bottom: 1rem;
	}
	.recover :global(a) {
		display: inline-block;
		font-size: inherit;
	}
</style>
