<script lang="ts">
	/** Mes activités (FS PROP-01) : mes prochaines séances, puis chaque activité et ses propositions. */
	import Add from 'carbon-icons-svelte/lib/Add.svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listMyActivities } from '#lib/api/generated/endpoints/activity/activity.ts';
	import { listMyProposals } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import { listMySessions } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { navigate } from '#lib/account/navigate.ts';
	import { allPages } from '#lib/account/pages.ts';
	import Section from '#lib/account/Section.svelte';
	import type { HostedSession, MyActivity, MyProposal } from '#lib/account/types.ts';
	import { isPast } from '#lib/account/when.ts';
	import ActivityCard from '#lib/activities/ActivityCard.svelte';
	import SessionCard from '#lib/activities/SessionCard.svelte';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const query = createQuery(async () => {
		const [activities, proposals, sessions] = await Promise.all([
			allPages<MyActivity>((params) => api(listMyActivities(params))),
			allPages<MyProposal>((params) => api(listMyProposals(params))),
			allPages<HostedSession>((params) => api(listMySessions(params)))
		]);
		const now = new Date();
		return {
			activities,
			proposals,
			upcoming: sessions
				.filter((session) => !isPast(session, now))
				.sort((a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt)),
			past: sessions
				.filter((session) => isPast(session, now))
				.sort((a, b) => Date.parse(b.startsAt) - Date.parse(a.startsAt))
		};
	});
</script>

<Page title={$_('activities.title')} subtitle={$_('activities.subtitle')}>
	{#snippet actions()}
		<LinkButton to="/account/propose" testid="propose">
			{$_('activities.propose.action')}
		</LinkButton>
		<ActionButton
			kind="tertiary"
			icon={Add}
			write={false}
			onclick={() => void navigate('/account/activities/new')}
			testid="new-activity"
		>
			{$_('activities.new.action')}
		</ActionButton>
	{/snippet}

	<QueryView
		{query}
		isEmpty={({ activities, upcoming, past }) =>
			activities.length + upcoming.length + past.length === 0}
		emptyTitle={$_('activities.empty')}
		emptyText={$_('activities.emptyText')}
	>
		{#snippet children({ activities, proposals, upcoming, past })}
			{#if upcoming.length > 0}
				<Section title={$_('activities.sessions.upcoming')} testid="upcoming-sessions">
					<CardList items={upcoming} key={({ id }) => id}>
						{#snippet children(session)}<SessionCard {session} />{/snippet}
					</CardList>
				</Section>
			{/if}
			{#if activities.length > 0}
				<Section title={$_('activities.list')}>
					<CardList items={activities} key={({ id }) => id} testid="activities">
						{#snippet children(activity)}
							<ActivityCard
								{activity}
								proposals={proposals.filter(({ activityId }) => activityId === activity.id)}
							/>
						{/snippet}
					</CardList>
				</Section>
			{/if}
			{#if past.length > 0}
				<Section title={$_('activities.sessions.past')}>
					<CardList items={past} key={({ id }) => id}>
						{#snippet children(session)}<SessionCard {session} />{/snippet}
					</CardList>
				</Section>
			{/if}
		{/snippet}
	</QueryView>
</Page>
