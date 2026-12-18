<script lang="ts">
	/**
	 * Proposer une activité (FS PROP-04), consultable sans compte. `?event=<adresse>` ouvre le
	 * formulaire de cet évènement ; sans évènement, la page liste ceux qui acceptent des propositions.
	 */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { listMyActivities } from '#lib/api/generated/endpoints/activity/activity.ts';
	import { listMyProposals } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { openEvents, publicEventBySlug } from '#lib/account/events.ts';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import Notice from '#lib/account/Notice.svelte';
	import { allPages } from '#lib/account/pages.ts';
	import type { MyActivity, MyProposal } from '#lib/account/types.ts';
	import { loadOffer } from '#lib/activities/offer.ts';
	import ProposalForm from '#lib/activities/ProposalForm.svelte';
	import { proposePath } from '#lib/activities/draft.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { eventDates } from '#lib/site/format.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const slug = $derived(page.url.searchParams.get('event'));
	const activityId = $derived(page.url.searchParams.get('activity') ?? undefined);

	const choices = createQuery(async () =>
		slug ? [] : openEvents(({ proposalsOpen }) => proposalsOpen)
	);

	const query = createQuery(async () => {
		const current = slug;
		const connected = session.authenticated;
		if (!current) return undefined;
		const event = await publicEventBySlug(current);
		if (!event) return null;
		const [offer, activities, proposals] = await Promise.all([
			loadOffer(event, connected),
			connected
				? allPages<MyActivity>((params) => api(listMyActivities(params)))
				: Promise.resolve([]),
			connected
				? allPages<MyProposal>((params) => api(listMyProposals({ ...params, eventId: event.id })))
				: Promise.resolve([])
		]);
		return { event, offer, activities, proposals };
	});
	const suffix = $derived(activityId ? `&activity=${encodeURIComponent(activityId)}` : '');
</script>

<Page
	title={$_('activities.propose.title')}
	subtitle={query.data ? query.data.event.name : undefined}
	breadcrumb={session.authenticated
		? [
				{ label: $_('account.nav.activities'), to: '/account/activities' },
				{ label: $_('activities.propose.title') }
			]
		: []}
>
	{#if !slug}
		<p class="intro">{$_('activities.propose.chooseEvent')}</p>
		<QueryView
			query={choices}
			isEmpty={(events) => events.length === 0}
			emptyTitle={$_('activities.propose.noEvent')}
			emptyText={$_('activities.propose.noEventText')}
		>
			{#snippet children(events)}
				<CardList items={events} key={({ id }) => id} testid="proposable-events">
					{#snippet children(event)}
						<ItemCard
							title={event.name}
							to={`${proposePath(event.slug)}${suffix}`}
							headingLevel={2}
						>
							<p>{eventDates(event, event.timezone, $locale ?? 'fr')}</p>
							<p class="meta">{[event.venueName, event.venueCity].filter(Boolean).join(', ')}</p>
						</ItemCard>
					{/snippet}
				</CardList>
			{/snippet}
		</QueryView>
	{:else}
		<QueryView {query}>
			{#snippet children(loaded)}
				{#if loaded === null || (loaded && !loaded.event.proposalsOpen)}
					<Notice title={$_('activities.propose.closed')} tone="warning" testid="propose-closed">
						<p>{$_('activities.propose.closedText')}</p>
						<LinkButton to="/account/propose" kind="tertiary">
							{$_('activities.propose.otherEvent')}
						</LinkButton>
					</Notice>
				{:else if loaded}
					<p class="intro">
						{eventDates(loaded.event, loaded.event.timezone, $locale ?? 'fr')} — {loaded.event
							.venueName}
					</p>
					<TimezoneNotice timeZone={loaded.event.timezone} at={loaded.event.startsAt} />
					{#key `${loaded.event.id}-${session.authenticated}`}
						<ProposalForm
							event={loaded.event}
							offer={loaded.offer}
							activities={loaded.activities}
							proposals={loaded.proposals}
							{activityId}
						/>
					{/key}
				{/if}
			{/snippet}
		</QueryView>
	{/if}
</Page>

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 1rem;
	}
</style>
