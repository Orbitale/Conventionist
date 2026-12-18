<script lang="ts">
	/**
	 * Demandes des animateurs : modifications d'une activité déjà placée (FS PROP-14) et annulations
	 * de séance (FS PROP-13). Ouvertes par défaut ; les demandes traitées restent consultables.
	 */
	import { Tag, Toggle } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		acceptActivityUpdate,
		declineActivityUpdate,
		listActivityUpdateRequests
	} from '#lib/api/generated/endpoints/activity/activity.ts';
	import {
		declineSessionCancellation,
		listSessionCancellationRequests
	} from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import type {
		ActivityUpdateRequestForManagerJsonld,
		SessionCancellationRequestForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import AcceptCancellationModal from '#lib/proposals/AcceptCancellationModal.svelte';
	import DecisionModal from '#lib/proposals/DecisionModal.svelte';
	import { dayLabel, dayOf, timeRange } from '#lib/schedule/days.ts';
	import RichText from '#lib/session/RichText.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	type Update = ActivityUpdateRequestForManagerJsonld;
	type Cancellation = SessionCancellationRequestForManagerJsonld;

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}`);
	const zone = $derived(workspace.event.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	let history = $state(false);
	const filter = $derived(history ? {} : { status: 'open' as const });

	const cancellations = createQuery(() => {
		const status = filter;
		return fetchAll<Cancellation>((range) =>
			api(listSessionCancellationRequests(workspace.id, { ...range, ...status }))
		);
	});
	const updates = createQuery(() => {
		const status = filter;
		return fetchAll<Update>((range) =>
			api(listActivityUpdateRequests(workspace.id, { ...range, ...status }))
		);
	});

	let accepting = $state.raw<Cancellation>();
	let refusing = $state.raw<
		{ kind: 'cancellation'; request: Cancellation } | { kind: 'update'; request: Update }
	>();

	async function accept(request: Update) {
		try {
			await api(acceptActivityUpdate(request.id));
			notifySuccess(
				$_('proposals.requests.updateAccepted', { values: { name: request.currentName } })
			);
		} catch (error) {
			notifyEventError(error);
		}
		await updates.reload();
	}

	async function refuse(message: string | null) {
		if (!refusing) return;
		if (refusing.kind === 'update') {
			await api(declineActivityUpdate(refusing.request.id, { message }));
			await updates.reload();
		} else {
			await api(declineSessionCancellation(refusing.request.id, { message }));
			await cancellations.reload();
		}
		notifySuccess($_('proposals.requests.declined'));
	}

	const changes = (request: Update) =>
		[
			{ key: 'name', before: request.currentName, after: request.proposedName },
			{
				key: 'type',
				before: $_(`site.types.${request.currentType}`),
				after: request.proposedType ? $_(`site.types.${request.proposedType}`) : null
			},
			{ key: 'audience', before: request.currentAudience ?? '', after: request.proposedAudience }
		].filter(({ before, after }) => after !== null && after !== undefined && after !== before);
</script>

{#snippet state(status: 'open' | 'accepted' | 'declined')}
	{#if status !== 'open'}
		<Tag type={status === 'accepted' ? 'green' : 'red'}>{$_(`proposals.requests.${status}`)}</Tag>
	{/if}
{/snippet}

<EventPage title={$_('proposals.requests.title')} section="proposals">
	<Toggle
		size="sm"
		labelText={$_('proposals.requests.history')}
		labelA={$_('schedule.filter.off')}
		labelB={$_('schedule.filter.on')}
		bind:toggled={history}
	/>

	<section aria-labelledby="cancellations-title" data-testid="cancellation-requests">
		<h2 id="cancellations-title">{$_('proposals.requests.cancellations')}</h2>
		<QueryView
			query={cancellations}
			isEmpty={(list) => list.length === 0}
			emptyTitle={$_('proposals.requests.noCancellation')}
		>
			{#snippet children(list)}
				<ul>
					{#each list as request (request.id)}
						<li>
							<h3>
								<AppLink to={`${base}/schedule/sessions/${request.sessionId}`}>
									{request.sessionTitle}
								</AppLink>
								{@render state(request.status)}
							</h3>
							<p>
								{dayLabel(dayOf(request.startsAt, zone), lang, 'short')}
								{timeRange(request, zone, $_('schedule.nextDay'))}
							</p>
							<p class="hint">
								{$_('proposals.requests.askedBy', {
									values: {
										name: request.requestedByName,
										date: formatDate(request.createdAt, lang, zone)
									}
								})}
							</p>
							{#if request.reason}<p class="quote">{request.reason}</p>{/if}
							{#if request.status === 'open' && !workspace.readonly}
								<div class="buttons">
									<ActionButton
										kind="danger-tertiary"
										size="small"
										onclick={() => (accepting = request)}
										testid="cancellation-accept"
									>
										{$_('proposals.requests.acceptCancellation')}
									</ActionButton>
									<ActionButton
										kind="ghost"
										size="small"
										onclick={() => (refusing = { kind: 'cancellation', request })}
										testid="cancellation-decline"
									>
										{$_('proposals.requests.decline')}
									</ActionButton>
								</div>
							{/if}
						</li>
					{/each}
				</ul>
			{/snippet}
		</QueryView>
	</section>

	<section aria-labelledby="updates-title" data-testid="update-requests">
		<h2 id="updates-title">{$_('proposals.requests.updates')}</h2>
		<p class="hint">{$_('proposals.requests.updatesHelp')}</p>
		<QueryView
			query={updates}
			isEmpty={(list) => list.length === 0}
			emptyTitle={$_('proposals.requests.noUpdate')}
		>
			{#snippet children(list)}
				<ul>
					{#each list as request (request.id)}
						<li>
							<h3>{request.currentName} {@render state(request.status)}</h3>
							<p class="hint">
								{$_('proposals.requests.updateMeta', {
									values: {
										count: request.sessionCount,
										date: formatDate(request.createdAt, lang, zone)
									}
								})}
							</p>
							{#if request.kind === 'host_added'}
								<p>
									{$_('proposals.requests.hostAdded', {
										values: { name: request.hostDisplayName ?? '' }
									})}
								</p>
							{:else}
								<dl>
									{#each changes(request) as change (change.key)}
										<dt>{$_(`proposals.requests.fields.${change.key}`)}</dt>
										<dd>
											{#if change.before}<del>{change.before}</del>{/if}
											<ins>{change.after}</ins>
										</dd>
									{/each}
								</dl>
								{#if request.proposedDescription && request.proposedDescription !== request.currentDescription}
									<details>
										<summary>{$_('proposals.requests.newDescription')}</summary>
										<RichText html={request.proposedDescription} />
									</details>
								{/if}
							{/if}
							{#if request.status === 'open' && !workspace.readonly}
								<div class="buttons">
									<ActionButton
										kind="tertiary"
										size="small"
										onclick={() => void accept(request)}
										testid="update-accept"
									>
										{$_('proposals.requests.acceptUpdate')}
									</ActionButton>
									<ActionButton
										kind="ghost"
										size="small"
										onclick={() => (refusing = { kind: 'update', request })}
										testid="update-decline"
									>
										{$_('proposals.requests.decline')}
									</ActionButton>
								</div>
							{/if}
						</li>
					{/each}
				</ul>
			{/snippet}
		</QueryView>
	</section>
</EventPage>

{#if accepting}
	<AcceptCancellationModal
		request={accepting}
		onclose={() => (accepting = undefined)}
		onaccepted={async () => {
			notifySuccess($_('schedule.cancel.done'));
			await cancellations.reload();
		}}
	/>
{/if}
{#if refusing}
	<DecisionModal
		heading={$_('proposals.requests.declineTitle')}
		text={$_('proposals.requests.declineText')}
		submitLabel={$_('proposals.requests.decline')}
		submit={refuse}
		onclose={() => (refusing = undefined)}
	/>
{/if}

<style>
	section {
		margin-top: 2rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	h3 {
		font-size: 1rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	.hint {
		max-width: 44rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	ul {
		max-width: 44rem;
		margin: 0.5rem 0 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-direction: column;
		gap: 0.25rem;
		margin-bottom: 0.5rem;
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
	}
	.quote {
		padding-left: 0.75rem;
		border-left: 3px solid var(--cds-border-strong, #8d8d8d);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-top: 0.5rem;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	dd {
		margin-bottom: 0.5rem;
		overflow-wrap: anywhere;
	}
	del {
		margin-right: 0.5rem;
		color: var(--cds-text-secondary, #525252);
	}
	ins {
		font-weight: 600;
		text-decoration: none;
	}
	summary {
		min-height: 1.5rem;
		cursor: pointer;
	}
</style>
