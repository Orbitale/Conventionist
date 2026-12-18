<script lang="ts">
	/** Tableau de bord d'un évènement (FS EVT-03) : ce qui attend une action, puis où on en est. */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getEventDashboard, listEventAlerts } from '#lib/api/generated/endpoints/event/event.ts';
	import type { EventAlertJsonld, EventDashboardJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { alertLinks } from '#lib/events/alerts.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import PublicationPanel from '#lib/events/PublicationPanel.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatNumber } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}`);
	const dashboard = createQuery(() => api(getEventDashboard(workspace.id)));
	const alerts = createQuery(() => api(listEventAlerts(workspace.id)));

	const number = (value: number) => formatNumber(value, $locale ?? DEFAULT_LOCALE);

	function todo(data: EventDashboardJsonld) {
		return [
			{ key: 'pendingProposals', count: data.pendingProposals, to: `${base}/proposals` },
			{
				key: 'shortlistedProposals',
				count: data.shortlistedProposals,
				to: `${base}/proposals?status=shortlisted`
			},
			{
				key: 'openCancellationRequests',
				count: data.openCancellationRequests,
				to: `${base}/proposals/requests`
			},
			{
				key: 'pendingActivityUpdates',
				count: data.pendingActivityUpdates,
				to: `${base}/proposals/requests`
			},
			{
				key: 'pendingVolunteers',
				count: data.pendingVolunteers,
				to: `${base}/volunteers/people`
			},
			{
				key: 'openVolunteerRequests',
				count: data.openVolunteerRequests,
				to: `${base}/volunteers/requests`
			},
			{ key: 'understaffedShifts', count: data.understaffedShifts, to: `${base}/volunteers` }
		].filter(({ count }) => count > 0);
	}

	function figures(data: EventDashboardJsonld) {
		return [
			{
				key: 'slots',
				value: `${number(data.filledSlots)} / ${number(data.filledSlots + data.emptySlots)}`,
				help: $_('events.dashboard.figures.slotsHelp', { values: { count: data.emptySlots } }),
				to: `${base}/schedule?view=list&state=empty`
			},
			{
				key: 'seats',
				value: number(data.seatsTaken),
				help: $_(
					`events.dashboard.figures.${data.totalCapacity > 0 ? 'seatsHelp' : 'seatsUnlimited'}`,
					{
						values: { count: data.unlimitedSessions, capacity: data.totalCapacity }
					}
				),
				to: `${base}/registrations`
			},
			{
				key: 'hours',
				value: number(Math.round(data.hoursToFill * 10) / 10),
				help: $_('events.dashboard.figures.hoursHelp'),
				to: `${base}/volunteers`
			}
		];
	}

	const label = (alert: EventAlertJsonld, type: string, index = 0) =>
		alert.subjects.filter((subject) => subject.type === type)[index]?.label ?? '';
	const alertText = (alert: EventAlertJsonld) =>
		$_(`events.alerts.${alert.code}`, {
			default: alert.subjects.map((subject) => subject.label).join(' · '),
			values: {
				shift: label(alert, 'shift'),
				user: label(alert, 'user'),
				first: label(alert, 'session'),
				second: label(alert, 'session', 1)
			}
		});

	const publicationDone = $derived(
		(workspace.event.status === 'published' && workspace.event.schedulePublished) ||
			workspace.readonly
	);
</script>

<EventPage title={$_('events.dashboard.title')}>
	<QueryView query={dashboard}>
		{#snippet children(data)}
			{const items = $derived(todo(data))}
			<section aria-labelledby="todo-title" data-testid="dashboard-todo">
				<h2 id="todo-title">{$_('events.dashboard.todo')}</h2>
				{#if items.length === 0}
					<p class="muted">{$_('events.dashboard.nothing')}</p>
				{:else}
					<ul class="todo">
						{#each items as item (item.key)}
							<li>
								<AppLink to={item.to}>
									{$_(`events.dashboard.actions.${item.key}`, { values: { count: item.count } })}
								</AppLink>
							</li>
						{/each}
					</ul>
				{/if}
			</section>

			<QueryView query={alerts}>
				{#snippet children(list)}
					{const found = $derived(collection<EventAlertJsonld>(list).member)}
					{#if found.length > 0}
						<section aria-labelledby="alerts-title" data-testid="dashboard-alerts">
							<h2 id="alerts-title">
								{$_('events.dashboard.alerts', { values: { count: found.length } })}
							</h2>
							<ul class="alerts">
								{#each found as alert, index (index)}
									<li>
										<span>{alertText(alert)}</span>
										<span class="links">
											{#each alertLinks(alert, base) as link (link.to)}
												<AppLink to={link.to}>
													{$_('events.alerts.open', { values: { name: link.label } })}
												</AppLink>
											{/each}
										</span>
									</li>
								{/each}
							</ul>
						</section>
					{/if}
				{/snippet}
			</QueryView>

			{#if !publicationDone}
				<section aria-labelledby="publication-title">
					<h2 id="publication-title">{$_('events.dashboard.publication')}</h2>
					<PublicationPanel />
					<p class="preview">
						<AppLink to={`${base}/settings/publication`}>
							{$_('events.publication.previewLink')}
						</AppLink>
					</p>
				</section>
			{:else if workspace.event.status === 'published'}
				<p class="preview">
					<AppLink to={`/e/${workspace.event.slug}`}>{$_('events.publication.event.view')}</AppLink>
				</p>
			{/if}

			<section aria-labelledby="figures-title" data-testid="dashboard-figures">
				<h2 id="figures-title">{$_('events.dashboard.state')}</h2>
				<dl class="figures">
					{#each figures(data) as figure (figure.key)}
						<div>
							<dt>
								<AppLink to={figure.to}>{$_(`events.dashboard.figures.${figure.key}`)}</AppLink>
							</dt>
							<dd class="value">{figure.value}</dd>
							<dd class="muted">{figure.help}</dd>
						</div>
					{/each}
				</dl>
			</section>
		{/snippet}
	</QueryView>
</EventPage>

<style>
	section {
		margin-block: 1.5rem 2.5rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.muted {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.todo li {
		max-width: 44rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.todo :global(a) {
		display: flex;
		align-items: center;
		min-height: 3rem;
		padding: 0.5rem 0;
		font-size: 1rem;
	}
	.alerts li {
		max-width: 44rem;
		margin-bottom: 0.5rem;
		padding: 0.75rem 1rem;
		border-left: 3px solid var(--cds-support-warning, #f1c21b);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.links {
		display: flex;
		flex-wrap: wrap;
		gap: 0 1.5rem;
	}
	.links :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 1.5rem;
	}
	.preview {
		margin-top: 1rem;
	}
	.figures {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
		gap: 1rem;
	}
	.figures > div {
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
	}
	.value {
		margin-block: 0.25rem;
		font-size: 1.75rem;
		font-weight: 300;
		font-variant-numeric: tabular-nums;
	}
</style>
