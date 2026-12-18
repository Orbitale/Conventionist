<script lang="ts">
	/** Une proposition (FS PROP-07) : son contenu, la décision, le placement. */
	import { Tag } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api, StaleObjectError } from '#lib/api/errors.ts';
	import {
		declineProposal,
		getProposal,
		reopenProposal,
		shortlistProposal
	} from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import type { ProposalForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchLocations } from '#lib/events/api.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { dayLabel, dayOf, eventDays, timeRange } from '#lib/schedule/days.ts';
	import RichText from '#lib/session/RichText.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import DecisionModal from './DecisionModal.svelte';
	import PlaceProposal from './PlaceProposal.svelte';
	import { canDecide, remainingSessions, STATUS_COLORS } from './rules.ts';

	let { proposalId }: { proposalId: string } = $props();

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}`);
	const zone = $derived(workspace.event.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);

	const query = createQuery(async () => {
		const [proposal, locations] = await Promise.all([
			api(getProposal(proposalId)),
			fetchLocations(workspace.event.venueId)
		]);
		return { proposal, locations };
	});

	let deciding = $state<'shortlist' | 'decline'>();

	async function decide(proposal: ProposalForManagerJsonld, message: string | null) {
		const send = deciding === 'decline' ? declineProposal : shortlistProposal;
		try {
			await api(send(proposal.id, { version: proposal.version, message }));
		} catch (error) {
			if (error instanceof StaleObjectError) await query.reload();
			throw error;
		}
		notifySuccess(
			$_(`proposals.decision.${deciding}.done`, { values: { name: proposal.activityName } })
		);
		await query.reload();
	}

	async function reopen(proposal: ProposalForManagerJsonld) {
		try {
			await api(reopenProposal(proposal.id, { version: proposal.version }));
			notifySuccess(
				$_('proposals.decision.reopen.done', { values: { name: proposal.activityName } })
			);
		} catch (error) {
			notifyEventError(error);
		}
		await query.reload();
	}

	const facts = (proposal: ProposalForManagerJsonld) =>
		[
			['hosts', proposal.hosts.join(', ')],
			[
				'duration',
				proposal.usualDurationMinutes
					? $_('proposals.detail.minutes', { values: { count: proposal.usualDurationMinutes } })
					: ''
			],
			[
				'participants',
				[proposal.minParticipants, proposal.maxParticipants]
					.filter((value) => value !== null && value !== undefined)
					.join(' – ')
			],
			['audience', proposal.audience],
			['equipment', proposal.requiredEquipment],
			['needs', proposal.specialNeeds],
			['message', proposal.message],
			['answer', proposal.organizerMessage]
		].filter((fact): fact is [string, string] => Boolean(fact[1]));
</script>

<EventPage
	title={query.data?.proposal.activityName ?? $_('proposals.detail.title')}
	crumbs={[{ label: $_('proposals.title'), to: '/proposals' }]}
>
	<QueryView {query}>
		{#snippet children({ proposal, locations })}
			<p class="state" data-testid="proposal-status" data-status={proposal.status}>
				<Tag type={STATUS_COLORS[proposal.status]}>
					{$_(`proposals.status.${proposal.status}`)}
				</Tag>
				<Tag type="gray">{$_(`site.types.${proposal.activityType}`)}</Tag>
				<span class="hint">
					{$_('proposals.detail.received', {
						values: { date: formatDate(proposal.createdAt, lang, zone) }
					})}
				</span>
			</p>

			{#if !workspace.readonly}
				<div class="decisions">
					{#if canDecide('shortlist', proposal.status)}
						<ActionButton
							kind="primary"
							size="field"
							onclick={() => (deciding = 'shortlist')}
							testid="proposal-shortlist"
						>
							{$_('proposals.decision.shortlist.action')}
						</ActionButton>
					{/if}
					{#if canDecide('decline', proposal.status)}
						<ActionButton
							kind="danger-tertiary"
							size="field"
							onclick={() => (deciding = 'decline')}
							testid="proposal-decline"
						>
							{$_('proposals.decision.decline.action')}
						</ActionButton>
					{/if}
					{#if canDecide('reopen', proposal.status)}
						<ActionButton
							kind="ghost"
							size="field"
							onclick={() => void reopen(proposal)}
							testid="proposal-reopen"
						>
							{$_('proposals.decision.reopen.action')}
						</ActionButton>
					{/if}
				</div>
			{/if}

			<section aria-labelledby="content-title">
				<h2 id="content-title">{$_('proposals.detail.content')}</h2>
				{#if proposal.activityDescription}<RichText html={proposal.activityDescription} />{/if}
				<dl>
					{#each facts(proposal) as [key, value] (key)}
						<div>
							<dt>{$_(`proposals.detail.${key}`)}</dt>
							<dd>{value}</dd>
						</div>
					{/each}
				</dl>
			</section>

			<section aria-labelledby="sessions-title">
				<h2 id="sessions-title">{$_('proposals.detail.sessions')}</h2>
				<p>
					{$_('proposals.detail.wanted', {
						values: {
							count: proposal.desiredSessionCount,
							remaining: remainingSessions(proposal)
						}
					})}
				</p>
				{#if proposal.sessions.length > 0}
					<ul data-testid="proposal-sessions">
						{#each proposal.sessions as session (session.id)}
							<li>
								<AppLink to={`${base}/schedule/sessions/${session.id}`}>
									{dayLabel(dayOf(session.startsAt, zone), lang, 'short')}
									{timeRange(session, zone, $_('schedule.nextDay'))} — {session.locationFullName}
								</AppLink>
								{#if session.status === 'cancelled'}({$_('schedule.session.cancelled')}){/if}
							</li>
						{/each}
					</ul>
				{/if}
			</section>

			{#if (canDecide('place', proposal.status) || proposal.status === 'submitted') && !workspace.readonly}
				<section aria-labelledby="place">
					<h2 id="place">{$_('proposals.place.title')}</h2>
					<ReadOnly>
						<PlaceProposal
							{proposal}
							{locations}
							allowed={canDecide('place', proposal.status)}
							days={eventDays(workspace.event, zone)}
							timeZone={zone}
							onplaced={(sessionId) => {
								notifySuccess(
									$_('proposals.place.done', { values: { name: proposal.activityName } })
								);
								void navigate(`${base}/schedule/sessions/${sessionId}`);
							}}
						/>
					</ReadOnly>
				</section>
			{/if}

			{#if deciding}
				<DecisionModal
					heading={$_(`proposals.decision.${deciding}.title`, {
						values: { name: proposal.activityName }
					})}
					text={$_(`proposals.decision.${deciding}.text`)}
					submitLabel={$_(`proposals.decision.${deciding}.action`)}
					danger={deciding === 'decline'}
					submit={(message) => decide(proposal, message)}
					onclose={() => (deciding = undefined)}
				/>
			{/if}
		{/snippet}
	</QueryView>
</EventPage>

<style>
	section {
		margin-top: 2.5rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.state :global(.bx--tag:first-child) {
		margin-left: 0;
	}
	.hint {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.decisions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-top: 0.75rem;
	}
	dl {
		display: flex;
		flex-direction: column;
		gap: 0.75rem;
		max-width: 44rem;
		margin-top: 0.75rem;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	dd {
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	ul {
		margin: 0.5rem 0 0 1.25rem;
		list-style: disc;
	}
</style>
