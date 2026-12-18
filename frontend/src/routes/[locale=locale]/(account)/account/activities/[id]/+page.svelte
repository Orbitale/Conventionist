<script lang="ts">
	/** Une activité : propositions, animateurs, mises à jour en validation, fiche (FS PROP-01 à 03, 12, 14). */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		deleteActivity,
		getActivity,
		listMyActivityUpdateRequests
	} from '#lib/api/generated/endpoints/activity/activity.ts';
	import { listMyProposals } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { notifyAccountError } from '#lib/account/errors.ts';
	import Facts from '#lib/account/Facts.svelte';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import { navigate } from '#lib/account/navigate.ts';
	import { allPages } from '#lib/account/pages.ts';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { MyProposal, MyUpdateRequest } from '#lib/account/types.ts';
	import HostsPanel from '#lib/activities/HostsPanel.svelte';
	import ProposalCard from '#lib/activities/ProposalCard.svelte';
	import { toneOf } from '#lib/activities/status.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import RichText from '#lib/session/RichText.svelte';
	import { durationLabel } from '#lib/site/format.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import BlockedNotice from '#lib/venues/BlockedNotice.svelte';
	import { blockersOf, type Blockers } from '#lib/venues/conflicts.ts';

	const id = $derived(page.params.id ?? '');
	const query = createQuery(async () => {
		const current = id;
		const [activity, proposals, updates] = await Promise.all([
			api(getActivity(current)),
			allPages<MyProposal>((params) => api(listMyProposals(params))),
			allPages<MyUpdateRequest>((params) => api(listMyActivityUpdateRequests(current, params)))
		]);
		return {
			activity,
			proposals: proposals.filter(({ activityId }) => activityId === current),
			updates
		};
	});

	let deleting = $state(false);
	/** Ce qui empêche la suppression (RT-03). */
	let blockers = $state.raw<Blockers>();
	async function remove(name: string) {
		if (!(await confirmDeletion(name))) return;
		deleting = true;
		blockers = undefined;
		try {
			await api(deleteActivity(id));
			notifySuccess($_('activities.deleted', { values: { name } }));
			await navigate('/account/activities');
		} catch (error) {
			// PROP-12 : dire ce qui empêche la suppression.
			blockers = blockersOf(error);
			if (!blockers) notifyAccountError(error);
		} finally {
			deleting = false;
		}
	}

	function participants(min?: number | null, max?: number | null): string | undefined {
		if (min && max) return $_('activities.participants.range', { values: { min, max } });
		if (min) return $_('activities.participants.min', { values: { min } });
		if (max) return $_('activities.participants.max', { values: { max } });
		return undefined;
	}
</script>

<Page
	title={query.data?.activity.name ?? $_('activities.one')}
	subtitle={query.data ? $_(`site.types.${query.data.activity.type}`) : undefined}
	breadcrumb={[
		{ label: $_('account.nav.activities'), to: '/account/activities' },
		{ label: query.data?.activity.name ?? '…' }
	]}
>
	{#snippet actions()}
		{#if query.data && !query.error}
			{#if query.data.activity.proposable}
				<LinkButton to={`/account/propose?activity=${id}`} testid="propose">
					{$_('activities.propose.this')}
				</LinkButton>
			{/if}
			<LinkButton to={`/account/activities/${id}/edit`} kind="tertiary" testid="edit-activity">
				{$_('activities.edit.action')}
			</LinkButton>
		{/if}
	{/snippet}

	<QueryView {query}>
		{#snippet children({ activity, proposals, updates })}
			<Section title={$_('activities.proposals')}>
				{#if proposals.length > 0}
					<CardList items={proposals} key={(proposal) => proposal.id} testid="proposals">
						{#snippet children(proposal)}
							<ProposalCard {proposal} title={proposal.eventName} />
						{/snippet}
					</CardList>
				{:else}
					<p>{$_('activities.neverProposed')}</p>
				{/if}
			</Section>

			{#if updates.length > 0}
				<Section
					title={$_('activities.updates.title')}
					intro={$_('activities.updates.intro')}
					testid="updates"
				>
					<CardList items={updates} key={(update) => update.id}>
						{#snippet children(update)}
							<ItemCard title={update.eventName} testid="update-request">
								{#snippet tags()}
									<StatusTag
										tone={toneOf(update.status)}
										label={$_(`activities.updates.status.${update.status}`)}
									/>
								{/snippet}
								<p class="meta">
									{$_(`activities.updates.kind.${update.kind}`)} ·
									{formatDate(update.decidedAt ?? update.createdAt, $locale ?? 'fr')}
								</p>
							</ItemCard>
						{/snippet}
					</CardList>
				</Section>
			{/if}

			<HostsPanel {activity} onchanged={() => query.reload()} />

			<Section title={$_('activities.sheet')}>
				<Facts
					items={[
						{
							label: $_('activities.form.duration'),
							value: activity.usualDurationMinutes
								? durationLabel(activity.usualDurationMinutes)
								: undefined
						},
						{
							label: $_('activities.participants.label'),
							value: participants(activity.minParticipants, activity.maxParticipants)
						},
						{ label: $_('activities.form.audience'), value: activity.audience },
						{ label: $_('activities.form.equipment'), value: activity.requiredEquipment },
						{ label: $_('activities.form.needs'), value: activity.specialNeeds }
					]}
				/>
				{#if activity.description}
					<RichText html={activity.description} />
				{:else}
					<p>{$_('activities.noDescription')}</p>
				{/if}
			</Section>

			<Section title={$_('activities.delete.title')} intro={$_('activities.delete.text')}>
				{#if blockers}
					<div class="blocked" role="alert">
						<BlockedNotice
							title={$_('activities.deleteBlocked')}
							{blockers}
							onclose={() => (blockers = undefined)}
						/>
					</div>
				{/if}
				<ActionButton
					kind="danger-tertiary"
					loading={deleting}
					onclick={() => void remove(activity.name)}
					testid="delete-activity"
				>
					{$_('activities.delete.action')}
				</ActionButton>
			</Section>
		{/snippet}
	</QueryView>
</Page>

<style>
	.blocked {
		margin-bottom: 1rem;
	}
</style>
