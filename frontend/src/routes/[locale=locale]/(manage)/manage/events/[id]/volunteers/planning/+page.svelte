<script lang="ts">
	/**
	 * Planning bénévole d'un jour (FS BENO-02) : frise par poste, ou la même chose en liste (par
	 * défaut sur téléphone). Montage et démontage compris. Le jour, l'équipe et la vue sont dans l'URL.
	 */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { MediaQuery } from 'svelte/reactivity';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate, setParams } from '#lib/events/navigate.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import DayPicker from '#lib/schedule/DayPicker.svelte';
	import { dayLabel, dayOf, defaultDay, eventDays, isDay } from '#lib/schedule/days.ts';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchAssignments, fetchOrganisation, type Organisation } from '#lib/volunteers/api.ts';
	import Segmented from '#lib/volunteers/Segmented.svelte';
	import ShiftBar from '#lib/volunteers/ShiftBar.svelte';
	import ShiftRows from '#lib/volunteers/ShiftRows.svelte';
	import { isActive, placeOf, staffingDays } from '#lib/volunteers/staffing.ts';
	import Timeline, { type TimelineGroup } from '#lib/volunteers/Timeline.svelte';
	import type { Assignment, Shift } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	type Data = Organisation & { assignments: Assignment[] };

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/volunteers`);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const zone = $derived(workspace.summary.timezone);
	const query = createQuery<Data>(async () => {
		const id = workspace.id;
		const [organisation, assignments] = await Promise.all([
			fetchOrganisation(id),
			fetchAssignments(id)
		]);
		return { ...organisation, assignments };
	});

	const params = $derived(page.url.searchParams);
	const team = $derived(params.get('team') ?? '');
	const wide = new MediaQuery('min-width: 42rem', true);
	const view = $derived(params.get('view') ?? (wide.current ? 'timeline' : 'list'));

	function planning(data: Data) {
		const days = staffingDays(workspace.summary, data.shifts, zone);
		const wanted = params.get('day');
		const day = isDay(wanted) ? wanted : defaultDay(days, new Date(), zone);
		const shifts = data.shifts
			.filter((shift) => !team || (shift.teamId ?? 'none') === team)
			.filter((shift) => dayOf(shift.startsAt, zone) <= day && eventDays(shift, zone).includes(day))
			.sort((a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt));
		// eslint-disable-next-line svelte/prefer-svelte-reactivity -- calcul local
		const people = new Map<string, string[]>();
		for (const assignment of data.assignments.filter(isActive)) {
			const names = people.get(assignment.shiftId) ?? [];
			people.set(assignment.shiftId, [...names, assignment.volunteerName]);
		}
		const groups: TimelineGroup<Shift>[] = [...data.teams, undefined]
			.map((entry) => ({
				id: entry?.id ?? 'none',
				label: entry?.name ?? $_('volunteers.teams.noTeam'),
				color: entry?.color,
				rows: data.posts
					.filter((post) => (post.teamId ?? undefined) === entry?.id)
					.map((post) => ({
						id: post.id,
						label: post.name,
						hint: placeOf(post),
						items: shifts.filter(({ postId }) => postId === post.id)
					}))
					.filter(({ items }) => items.length > 0)
			}))
			.filter(({ rows }) => rows.length > 0);
		return { days: days.includes(day) ? days : [...days, day].sort(), day, shifts, people, groups };
	}
</script>

<VolunteersPage title={$_('volunteers.planning.title')}>
	{#snippet actions()}
		{#if !workspace.readonly}
			<ActionButton
				testid="shift-new"
				onclick={() =>
					void navigate(
						`${base}/shifts/new${params.get('day') ? `?day=${params.get('day')}` : ''}`
					)}
			>
				{$_('volunteers.shift.new')}
			</ActionButton>
		{/if}
	{/snippet}
	<QueryView {query}>
		{#snippet children(data)}
			{const plan = $derived(planning(data))}
			<div class="toolbar">
				<DayPicker days={plan.days} value={plan.day} onchange={(day) => void setParams({ day })} />
				{#if data.teams.length > 1}
					<Select
						labelText={$_('volunteers.planning.team')}
						hideLabel
						bind:selected={() => team, (next) => void setParams({ team: String(next) })}
						data-testid="planning-team"
					>
						<SelectItem value="" text={$_('volunteers.planning.allTeams')} />
						{#each data.teams as entry (entry.id)}
							<SelectItem value={entry.id} text={entry.name} />
						{/each}
						{#if data.posts.some((post) => !post.teamId)}
							<SelectItem value="none" text={$_('volunteers.teams.noTeam')} />
						{/if}
					</Select>
				{/if}
				<div class="view">
					<Segmented
						label={$_('volunteers.planning.view')}
						options={[
							{ value: 'timeline', label: $_('volunteers.planning.timeline') },
							{ value: 'list', label: $_('volunteers.planning.list') }
						]}
						value={view === 'list' ? 'list' : 'timeline'}
						onchange={(next) => void setParams({ view: next })}
						testid="planning-view"
					/>
				</div>
			</div>

			<h2>{dayLabel(plan.day, lang)}</h2>
			{#if plan.shifts.length === 0}
				<EmptyState
					title={$_('volunteers.planning.emptyTitle')}
					text={data.posts.length === 0
						? $_('volunteers.coverage.emptyPosts')
						: $_('volunteers.planning.emptyText')}
				/>
			{:else if view === 'list'}
				<ShiftRows shifts={plan.shifts} posts={data.posts} people={plan.people} />
			{:else}
				<Timeline
					groups={plan.groups}
					day={plan.day}
					timeZone={zone}
					label={$_('volunteers.planning.timelineLabel', {
						values: { day: dayLabel(plan.day, lang) }
					})}
				>
					{#snippet item(shift)}
						<ShiftBar
							{shift}
							people={plan.people.get(shift.id) ?? []}
							to={`${base}/shifts/${shift.id}`}
							timeZone={zone}
						/>
					{/snippet}
				</Timeline>
				<p class="legend">{$_('volunteers.planning.legend')}</p>
			{/if}
		{/snippet}
	</QueryView>
</VolunteersPage>

<style>
	.toolbar {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 1rem;
		align-items: flex-end;
	}
	.toolbar :global(.bx--select) {
		width: auto;
	}
	.view {
		margin-left: auto;
	}
	h2 {
		margin-block: 1.5rem 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	h2::first-letter {
		text-transform: uppercase;
	}
	.legend {
		margin-top: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	@media (max-width: 41.98rem) {
		.view {
			margin-left: 0;
		}
	}
</style>
