<script lang="ts">
	/** Suivre, modifier ou retirer une proposition (FS PROP-05, PROP-06). */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		getMyProposal,
		withdrawMyProposal
	} from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { notifyAccountError } from '#lib/account/errors.ts';
	import { publicEventBySlug } from '#lib/account/events.ts';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import Notice from '#lib/account/Notice.svelte';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { MyProposal } from '#lib/account/types.ts';
	import { when } from '#lib/account/when.ts';
	import { loadOffer } from '#lib/activities/offer.ts';
	import { canEdit, canWithdraw } from '#lib/activities/proposal.ts';
	import ProposalEdit from '#lib/activities/ProposalEdit.svelte';
	import { toneOf } from '#lib/activities/status.ts';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const id = $derived(page.params.id ?? '');
	const query = createQuery(async () => {
		const proposal = await api(getMyProposal(id));
		const event = proposal.eventAvailable ? await publicEventBySlug(proposal.eventSlug) : undefined;
		return { proposal, event };
	});

	let editing = $state(false);
	let withdrawing = $state(false);
	const offer = createQuery(async () => {
		const event = editing ? query.data?.event : undefined;
		return event ? loadOffer(event, true) : undefined;
	});

	async function withdraw(proposal: MyProposal) {
		const accepted = await confirm({
			title: $_('activities.proposal.withdrawTitle'),
			message: $_('activities.proposal.withdrawText', {
				values: { activity: proposal.activityName, event: proposal.eventName }
			}),
			confirmLabel: $_('activities.proposal.withdraw'),
			danger: true
		});
		if (!accepted) return;
		withdrawing = true;
		try {
			await api(withdrawMyProposal(proposal.id, { version: proposal.version }));
			notifySuccess($_('activities.proposal.withdrawn'));
		} catch (error) {
			notifyAccountError(error);
		} finally {
			withdrawing = false;
			await query.reload();
		}
	}
</script>

<Page
	title={query.data?.proposal.activityName ?? $_('activities.proposal.title')}
	subtitle={query.data
		? $_('activities.proposal.for', { values: { event: query.data.proposal.eventName } })
		: undefined}
	breadcrumb={[
		{ label: $_('account.nav.activities'), to: '/account/activities' },
		...(query.data
			? [
					{
						label: query.data.proposal.activityName,
						to: `/account/activities/${query.data.proposal.activityId}`
					}
				]
			: []),
		{ label: $_('activities.proposal.title') }
	]}
>
	<QueryView {query}>
		{#snippet children({ proposal, event })}
			<div class="state" data-testid="proposal-state" data-status={proposal.status}>
				<StatusTag
					tone={toneOf(proposal.status)}
					label={$_(`activities.proposal.status.${proposal.status}`)}
				/>
				{#if !proposal.eventAvailable}
					<StatusTag tone="neutral" label={$_('account.eventUnavailable')} />
				{/if}
				<p>{$_(`activities.proposal.explain.${proposal.status}`)}</p>
			</div>

			{#if proposal.organizerMessage}
				<Notice title={$_('activities.proposal.organizerMessage')} testid="organizer-message">
					<p class="text">{proposal.organizerMessage}</p>
				</Notice>
			{/if}

			{const firstDate = $derived((proposal.sessions[0] ?? proposal.suggestions[0])?.startsAt)}
			{#if firstDate}<TimezoneNotice timeZone={proposal.timezone} at={firstDate} />{/if}

			{#if proposal.sessions.length > 0}
				<Section title={$_('activities.proposal.sessions')} testid="proposal-sessions">
					<CardList items={proposal.sessions} key={(item) => item.id}>
						{#snippet children(item)}
							<ItemCard title={when(item, $locale ?? 'fr')} to={`/account/sessions/${item.id}`}>
								{#snippet tags()}
									<StatusTag
										tone={toneOf(item.status)}
										label={$_(`activities.session.status.${item.status}`)}
									/>
								{/snippet}
								<p>{item.locationFullName}</p>
							</ItemCard>
						{/snippet}
					</CardList>
				</Section>
			{/if}

			{#if editing && event && offer.data}
				<Section title={$_('activities.proposal.edit')}>
					<ProposalEdit
						{proposal}
						{event}
						offer={offer.data}
						oncancel={() => (editing = false)}
						onsaved={async () => {
							editing = false;
							await query.reload();
						}}
					/>
				</Section>
			{:else}
				<Section title={$_('activities.proposal.request')} testid="proposal-request">
					<p>
						{$_('activities.proposal.count', { values: { count: proposal.desiredSessionCount } })}
					</p>
					{#if proposal.suggestions.length > 0}
						<p class="hint">{$_('activities.suggestions.notGuaranteed')}</p>
						<ul class="suggestions" data-testid="proposal-suggestions">
							{#each proposal.suggestions as suggestion, index (index)}
								<li>
									{when(suggestion, $locale ?? 'fr')}{suggestion.locationFullName
										? ` · ${suggestion.locationFullName}`
										: ''}
								</li>
							{/each}
						</ul>
					{:else}
						<p>{$_('activities.proposal.anywhere')}</p>
					{/if}
					{#if proposal.message}
						<h3>{$_('activities.propose.message')}</h3>
						<p class="text">{proposal.message}</p>
					{/if}
				</Section>
				<div class="actions">
					{#if canEdit(proposal) && event}
						<ActionButton
							kind="tertiary"
							write={false}
							onclick={() => (editing = true)}
							testid="edit-proposal"
						>
							{$_('activities.proposal.edit')}
						</ActionButton>
					{/if}
					{#if canWithdraw(proposal)}
						<ActionButton
							kind="danger-tertiary"
							loading={withdrawing}
							onclick={() => void withdraw(proposal)}
							testid="withdraw-proposal"
						>
							{$_('activities.proposal.withdraw')}
						</ActionButton>
					{/if}
				</div>
				{#if proposal.status === 'placed'}
					<p class="hint">{$_('activities.proposal.placedHelp')}</p>
				{/if}
				{#if event}
					<p class="event">
						<AppLink to={`/e/${event.slug}`} class="bx--link">
							{$_('account.seeEvent', { values: { name: proposal.eventName } })}
						</AppLink>
					</p>
				{/if}
			{/if}
		{/snippet}
	</QueryView>
</Page>

<style>
	.state {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		max-width: 52rem;
		margin-bottom: 1.5rem;
	}
	.text {
		white-space: pre-line;
	}
	.hint {
		color: var(--cds-text-secondary, #525252);
	}
	.suggestions {
		margin: 0.5rem 0 1rem 1.25rem;
		list-style: disc;
	}
	h3 {
		margin: 1rem 0 0.25rem;
		font-size: 1rem;
		font-weight: 600;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
		margin-bottom: 1.5rem;
	}
</style>
