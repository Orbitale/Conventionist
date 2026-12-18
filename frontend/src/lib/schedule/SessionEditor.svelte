<script lang="ts">
	/** Une séance (FS PROG-06 à PROG-09) : réglages, inscriptions, déplacement, annulation. */
	import { Tag } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getSession } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type { SessionForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchLocations } from '#lib/events/api.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import RichText from '#lib/session/RichText.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import CancelSessionModal from './CancelSessionModal.svelte';
	import { dayLabel, dayOf, eventDays, timeRange } from './days.ts';
	import MoveSession from './MoveSession.svelte';
	import SessionSettingsForm from './SessionSettingsForm.svelte';
	import { gaugeText } from './slot-text.ts';

	let { sessionId }: { sessionId: string } = $props();

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}`);
	const zone = $derived(workspace.event.timezone);

	let updated = $state.raw<SessionForManagerJsonld>();
	const query = createQuery(async () => {
		const [session, locations] = await Promise.all([
			api(getSession(sessionId)),
			fetchLocations(workspace.event.venueId)
		]);
		updated = undefined;
		return { session, locations };
	});
	const session = $derived(updated ?? query.data?.session);
	let cancelling = $state(false);
	/** Change à chaque séance relue : les formulaires repartent de la version à jour. */
	let revision = $state(0);

	function refresh(next: SessionForManagerJsonld) {
		updated = next;
		revision += 1;
	}
</script>

<EventPage
	title={session?.title ?? $_('schedule.session.title')}
	crumbs={[{ label: $_('schedule.title'), to: '/schedule' }]}
>
	<QueryView {query}>
		{#snippet children(data)}
			{const current = $derived(session ?? data.session)}
			{const day = $derived(dayOf(current.startsAt, zone))}
			<div class="summary" data-testid="session-summary">
				<p class="when">
					<strong>{current.locationFullName}</strong><br />
					{dayLabel(day, $locale ?? DEFAULT_LOCALE)},
					{timeRange(current, zone, $_('schedule.nextDay'))}
				</p>
				<p>
					<Tag type="gray">{$_(`site.types.${current.activityType}`)}</Tag>
					{#if current.status === 'cancelled'}
						<Tag type="red">{$_('schedule.session.cancelled')}</Tag>
					{:else if !current.visible}
						<Tag type="purple">{$_('schedule.slot.hidden')}</Tag>
					{/if}
				</p>
				{#if current.hosts.length > 0}
					<p>{$_('schedule.session.hosts', { values: { hosts: current.hosts.join(', ') } })}</p>
				{/if}
				{#if current.cancellationReason}
					<p>
						{$_('schedule.session.reason', { values: { reason: current.cancellationReason } })}
					</p>
				{/if}
				<ul class="links">
					<li>
						<AppLink to={`${base}/schedule?day=${day}`}>{$_('schedule.backToDay')}</AppLink>
					</li>
					{#if current.timeSlotId}
						<li>
							<AppLink to={`${base}/schedule/slots/${current.timeSlotId}?day=${day}`}>
								{$_('schedule.list.editSlot')}
							</AppLink>
						</li>
					{/if}
					{#if current.proposalId}
						<li>
							<AppLink to={`${base}/proposals/${current.proposalId}`}>
								{$_('schedule.session.proposal')}
							</AppLink>
						</li>
					{/if}
				</ul>
			</div>

			{#if current.access === 'registration' || current.registrationCount > 0}
				<section aria-labelledby="registrations-title">
					<h2 id="registrations-title">{$_('schedule.session.registrations')}</h2>
					<p>{gaugeText(current)}</p>
					<p>
						<AppLink to={`${base}/registrations/sessions/${current.id}`}>
							{$_('schedule.session.manageRegistrations')}
						</AppLink>
					</p>
				</section>
			{/if}

			{#if current.status === 'planned'}
				{#key revision}
					<section aria-labelledby="settings-title">
						<h2 id="settings-title">{$_('schedule.settings.title')}</h2>
						<ReadOnly>
							<SessionSettingsForm
								session={current}
								onsaved={(saved) => (updated = saved)}
								onreload={async () => {
									await query.reload();
									return query.data?.session;
								}}
							/>
						</ReadOnly>
					</section>
					{#if !workspace.readonly}
						<section aria-labelledby="move-title">
							<h2 id="move-title">{$_('schedule.moveSession.title')}</h2>
							<p class="hint">{$_('schedule.moveSession.help')}</p>
							<MoveSession
								session={current}
								eventId={workspace.id}
								days={eventDays(workspace.event, zone)}
								timeZone={zone}
								locations={data.locations}
								onmoved={(moved) => {
									refresh(moved);
									notifySuccess($_('schedule.move.done'));
								}}
							/>
						</section>
						<section aria-labelledby="cancel-title">
							<h2 id="cancel-title">{$_('schedule.cancel.heading')}</h2>
							<p class="hint">{$_('schedule.cancel.help')}</p>
							<ActionButton
								kind="danger-tertiary"
								size="field"
								onclick={() => (cancelling = true)}
								testid="session-cancel"
							>
								{$_('schedule.cancel.open')}
							</ActionButton>
						</section>
					{/if}
				{/key}
			{/if}

			{#if current.description}
				<section aria-labelledby="description-title">
					<h2 id="description-title">{$_('schedule.activity.description')}</h2>
					<RichText html={current.description} />
				</section>
			{/if}
		{/snippet}
	</QueryView>
</EventPage>

{#if cancelling && session}
	<CancelSessionModal
		{session}
		onclose={() => (cancelling = false)}
		oncancelled={(cancelled) => {
			refresh(cancelled);
			notifySuccess($_('schedule.cancel.done'));
		}}
	/>
{/if}

<style>
	section {
		margin-top: 2.5rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.summary {
		display: flex;
		flex-direction: column;
		gap: 0.5rem;
	}
	.summary :global(.bx--tag:first-child) {
		margin-left: 0;
	}
	.when {
		font-size: 1.125rem;
	}
	.links {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1.5rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.hint {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
