<script lang="ts">
	/**
	 * Inscriptions par séance (FS INS-08, PROG-06) : jauge, accès, ouverture une à une ou en lot,
	 * exports. La recherche et le jour sont dans l'URL.
	 */
	import { Checkbox, Tag } from 'carbon-components-svelte';
	import { SvelteSet } from 'svelte/reactivity';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { exportEventRegistrations } from '#lib/api/generated/endpoints/registration/registration.ts';
	import {
		closeSessionRegistrations,
		openRegistrationsForSessions,
		openSessionRegistrations
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type { SessionForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { saveFile } from '#lib/api/files.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { navigate, setParams } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import Gauge from '#lib/registrations/Gauge.svelte';
	import { fetchSessions, openable } from '#lib/registrations/registrations.ts';
	import DayPicker from '#lib/schedule/DayPicker.svelte';
	import { dayLabel, defaultDay, eventDays, timeRange } from '#lib/schedule/days.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/registrations`);
	const zone = $derived(workspace.event.timezone);
	const days = $derived(eventDays(workspace.event, zone));
	const day = $derived.by(() => {
		const asked = page.url.searchParams.get('day');
		return asked && days.includes(asked) ? asked : defaultDay(days, new Date(), zone);
	});

	const sessions = createQuery(() => fetchSessions(workspace.id, day));
	const selected = new SvelteSet<string>();
	$effect(() => {
		void day;
		selected.clear();
	});

	let busy = $state(false);
	async function run(work: () => Promise<unknown>, done: string) {
		busy = true;
		try {
			await work();
			notifySuccess(done);
		} catch (error) {
			notifyEventError(error);
		}
		await sessions.reload();
		busy = false;
	}

	const toggle = (session: SessionForManagerJsonld) =>
		run(
			() =>
				api(
					(session.registrationsOpen ? closeSessionRegistrations : openSessionRegistrations)(
						session.id,
						{ version: session.version }
					)
				),
			$_(session.registrationsOpen ? 'registrations.closed' : 'registrations.opened', {
				values: { title: session.title }
			})
		);

	const openSelection = () =>
		run(
			async () => {
				await api(openRegistrationsForSessions(workspace.id, { sessionIds: [...selected] }));
				selected.clear();
			},
			$_('registrations.bulkOpened', { values: { count: selected.size } })
		);

	async function download() {
		busy = true;
		try {
			const file = await api(exportEventRegistrations(workspace.id));
			await saveFile(file as unknown as Blob, `${workspace.event.slug}-inscriptions.csv`);
		} catch (error) {
			notifyEventError(error);
		}
		busy = false;
	}
</script>

<EventPage title={$_('registrations.title')} section="registrations">
	{#snippet actions()}
		<ActionButton
			kind="tertiary"
			write={false}
			onclick={() => void navigate(`${base}/print?day=${day}`)}
			testid="registrations-print"
		>
			{$_('registrations.sheets')}
		</ActionButton>
		<ActionButton
			kind="ghost"
			loading={busy}
			onclick={() => void download()}
			testid="registrations-export"
		>
			{$_('registrations.export')}
		</ActionButton>
	{/snippet}

	{#if !workspace.event.registrationsOpen}
		<p class="notice">
			{$_('registrations.eventClosed')}
			<AppLink to={`/manage/events/${workspace.id}/settings/openings`}>
				{$_('registrations.eventClosedLink')}
			</AppLink>
		</p>
	{/if}

	<DayPicker {days} value={day} onchange={(next) => void setParams({ day: next })} />
	<h2 aria-live="polite">{dayLabel(day, $locale ?? DEFAULT_LOCALE)}</h2>

	<QueryView
		query={sessions}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('registrations.noSession')}
		emptyText={$_('registrations.noSessionText')}
	>
		{#snippet children(list)}
			{const candidates = $derived(openable(list))}
			<ReadOnly>
				{#if candidates.length > 0}
					<div class="bulk">
						<Checkbox
							labelText={$_('registrations.selectAll', { values: { count: candidates.length } })}
							bind:checked={
								() => candidates.every(({ id }) => selected.has(id)),
								(value) => {
									if (value === candidates.every(({ id }) => selected.has(id))) return;
									for (const { id } of candidates) {
										if (value) selected.add(id);
										else selected.delete(id);
									}
								}
							}
						/>
						<ActionButton
							size="small"
							kind="tertiary"
							disabled={selected.size === 0}
							loading={busy}
							onclick={() => void openSelection()}
							testid="open-selection"
						>
							{$_('registrations.openSelection')}
						</ActionButton>
					</div>
				{/if}
				<ul data-testid="registration-sessions">
					{#each list as session (session.id)}
						<li data-testid="registration-session">
							<div class="check">
								{#if session.access === 'registration' && !session.registrationsOpen}
									<Checkbox
										hideLabel
										labelText={$_('registrations.select', { values: { title: session.title } })}
										bind:checked={
											() => selected.has(session.id),
											(value) => {
												if (value) selected.add(session.id);
												else selected.delete(session.id);
											}
										}
									/>
								{/if}
							</div>
							<div class="what">
								<AppLink to={`${base}/sessions/${session.id}`}>{session.title}</AppLink>
								<span class="meta">
									{timeRange(session, zone, $_('schedule.nextDay'))} — {session.locationFullName}
								</span>
							</div>
							{#if session.access === 'free'}
								<Tag type="gray">{$_('schedule.access.free')}</Tag>
							{:else}
								<Gauge {session} />
								<div class="toggle">
									<Tag type={session.registrationsOpen ? 'green' : 'gray'}>
										{$_(session.registrationsOpen ? 'registrations.open' : 'registrations.shut')}
									</Tag>
									<ActionButton
										kind="ghost"
										size="small"
										loading={busy}
										onclick={() => void toggle(session)}
										testid="toggle-registrations"
									>
										{$_(
											session.registrationsOpen ? 'registrations.close' : 'registrations.doOpen'
										)}<span class="bx--visually-hidden">
											&nbsp;: {session.title}
										</span>
									</ActionButton>
								</div>
							{/if}
						</li>
					{/each}
				</ul>
			</ReadOnly>
		{/snippet}
	</QueryView>
</EventPage>

<style>
	h2 {
		margin-block: 1rem 0.5rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.notice {
		max-width: 60rem;
		margin-bottom: 1rem;
		padding: 0.75rem 1rem;
		border-left: 3px solid var(--cds-support-info, #0043ce);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.bulk {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1.5rem;
		align-items: center;
		padding-block: 0.5rem;
	}
	.bulk :global(.bx--btn) {
		max-width: 100%;
		white-space: normal;
	}
	.bulk :global(.bx--form-item) {
		flex: none;
		margin: 0;
	}
	ul {
		margin: 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-strong, #8d8d8d);
		list-style: none;
	}
	li {
		display: grid;
		grid-template-columns: 1.5rem minmax(0, 1fr) 13rem 14rem;
		gap: 0.5rem 1rem;
		align-items: center;
		padding-block: 0.5rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.check :global(.bx--form-item) {
		margin: 0;
	}
	.what {
		display: flex;
		flex-direction: column;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.what :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 1.75rem;
		font-weight: 600;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.toggle {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: flex-end;
	}
	@media (max-width: 56rem) {
		li {
			grid-template-columns: 1.5rem minmax(0, 1fr);
		}
		li > :global(*:nth-child(n + 3)) {
			grid-column: 2;
			justify-content: flex-start;
			justify-self: start;
		}
		.toggle :global(.bx--tag) {
			margin-left: 0;
		}
	}
</style>
