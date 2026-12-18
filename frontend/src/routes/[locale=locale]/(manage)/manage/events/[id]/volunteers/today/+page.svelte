<script lang="ts">
	/**
	 * Jour J (FS BENO-10) : qui devrait être là, qui manque, qui part. Pensé pour un téléphone tenu à
	 * une main : gros boutons, retards en tête. Les affectations se relisent chaque minute.
	 */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { setParams } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import DayPicker from '#lib/schedule/DayPicker.svelte';
	import { dayLabel, dayOf, defaultDay, isDay, timeOf, timeRange } from '#lib/schedule/days.ts';
	import { createClock } from '#lib/site/clock.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchAssignments, fetchShifts } from '#lib/volunteers/api.ts';
	import AttendanceActions from '#lib/volunteers/AttendanceActions.svelte';
	import { phaseOf, staffingDays, understaffed, type DayPhase } from '#lib/volunteers/staffing.ts';
	import ShiftRows from '#lib/volunteers/ShiftRows.svelte';
	import StatusTag from '#lib/volunteers/StatusTag.svelte';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const PHASES: DayPhase[] = ['late', 'overdue', 'expected', 'present', 'upcoming', 'closed'];

	const workspace = useEvent();
	const zone = $derived(workspace.summary.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const clock = createClock();

	const query = createQuery(async () => {
		const id = workspace.id;
		const [shifts, assignments] = await Promise.all([fetchShifts(id), fetchAssignments(id)]);
		return { shifts, assignments };
	});
	const days = $derived(staffingDays(workspace.summary, query.data?.shifts ?? [], zone));
	const wanted = $derived(page.url.searchParams.get('day'));
	const day = $derived(isDay(wanted) ? wanted : defaultDay(days, clock.now, zone));

	const REFRESH_MS = 60_000;
	$effect(() => {
		const timer = setInterval(() => {
			if (document.visibilityState === 'visible') void query.reload();
		}, REFRESH_MS);
		return () => clearInterval(timer);
	});

	const groups = $derived.by(() => {
		const list = (query.data?.assignments ?? [])
			.filter(({ status }) => status !== 'removed')
			.filter(({ startsAt }) => dayOf(startsAt, zone) === day)
			.sort(
				(a, b) =>
					Date.parse(a.startsAt) - Date.parse(b.startsAt) ||
					a.volunteerName.localeCompare(b.volunteerName)
			);
		return PHASES.map((phase) => ({
			phase,
			items: list.filter((item) => phaseOf(item, clock.now) === phase)
		})).filter(({ items }) => items.length > 0);
	});
	const gaps = $derived(
		understaffed(
			(query.data?.shifts ?? []).filter(({ startsAt }) => dayOf(startsAt, zone) === day),
			clock.now
		)
	);
</script>

<VolunteersPage title={$_('volunteers.today.title')} subtitle={dayLabel(day, lang)}>
	<DayPicker {days} value={day} onchange={(next) => void setParams({ day: next })} />
	<QueryView {query}>
		{#if groups.length === 0}
			<EmptyState title={$_('volunteers.today.empty')} />
		{/if}
		<ReadOnly>
			{#each groups as { phase, items } (phase)}
				<section aria-labelledby="phase-{phase}" data-testid="phase-{phase}">
					<h2 id="phase-{phase}" class={phase}>
						{$_(`volunteers.today.phase.${phase}`, { values: { count: items.length } })}
					</h2>
					<ul>
						{#each items as assignment (assignment.id)}
							<li data-testid="attendance-row">
								<div class="who">
									<strong>{assignment.volunteerName}</strong>
									<span>
										<span class="time">{timeRange(assignment, zone)}</span>
										<AppLink
											to={`/manage/events/${workspace.id}/volunteers/shifts/${assignment.shiftId}`}
										>
											{assignment.postName}
										</AppLink>
									</span>
									{#if assignment.arrivedAt}
										<span class="meta">
											{$_(
												assignment.leftAt
													? 'volunteers.attendance.fromTo'
													: 'volunteers.attendance.since',
												{
													values: {
														from: timeOf(assignment.arrivedAt, zone),
														to: assignment.leftAt ? timeOf(assignment.leftAt, zone) : ''
													}
												}
											)}
											{#if assignment.hostDeclared}· {$_('volunteers.attendance.byHost')}{/if}
										</span>
									{/if}
									{#if phase === 'closed'}
										<StatusTag of="assignment" status={assignment.status} />
									{/if}
								</div>
								<AttendanceActions {assignment} large onchange={() => query.reload()} />
							</li>
						{/each}
					</ul>
				</section>
			{/each}
		</ReadOnly>
		{#if gaps.length > 0}
			<section aria-labelledby="today-gaps">
				<h2 id="today-gaps" class="late">
					{$_('volunteers.coverage.gaps', { values: { count: gaps.length } })}
				</h2>
				<ShiftRows shifts={gaps} posts={[]} />
			</section>
		{/if}
	</QueryView>
</VolunteersPage>

<style>
	section {
		max-width: 60rem;
		margin-block: 1.5rem;
	}
	h2 {
		padding-left: 0.625rem;
		border-left: 4px solid var(--cds-border-strong, #8d8d8d);
		font-size: 1.125rem;
		font-weight: 600;
	}
	.late {
		border-color: var(--cds-support-error, #da1e28);
	}
	.overdue,
	.expected {
		border-color: var(--cds-support-warning, #f1c21b);
	}
	.present {
		border-color: var(--cds-support-success, #24a148);
	}
	ul {
		margin: 0.75rem 0 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 0.75rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.who {
		display: flex;
		flex-direction: column;
		gap: 0.125rem;
		align-items: flex-start;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.who :global(a) {
		color: var(--cds-link-primary, #0f62fe);
	}
	.time {
		margin-right: 0.5rem;
		font-variant-numeric: tabular-nums;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
</style>
