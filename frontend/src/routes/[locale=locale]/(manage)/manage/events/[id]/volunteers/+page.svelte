<script lang="ts">
	/**
	 * Couverture (FS BENO-04) : « y a-t-il assez de bénévoles, sinon où et quand ? ». Le verdict, puis
	 * le tableau par jour et par équipe, lieu ou poste, puis les créneaux à pourvoir avec leur action.
	 */
	import CheckmarkFilled from 'carbon-icons-svelte/lib/CheckmarkFilled.svelte';
	import WarningAltFilled from 'carbon-icons-svelte/lib/WarningAltFilled.svelte';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate, setParams } from '#lib/events/navigate.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { dayLabel, dayOf } from '#lib/schedule/days.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchOrganisation, type Organisation } from '#lib/volunteers/api.ts';
	import Attention from '#lib/volunteers/Attention.svelte';
	import CoverageMatrix from '#lib/volunteers/CoverageMatrix.svelte';
	import CoverageSlices from '#lib/volunteers/CoverageSlices.svelte';
	import { hoursText } from '#lib/volunteers/format.ts';
	import Segmented from '#lib/volunteers/Segmented.svelte';
	import ShiftRows from '#lib/volunteers/ShiftRows.svelte';
	import {
		coverageMatrix,
		placeOf,
		staffingDays,
		understaffed,
		type Grouping
	} from '#lib/volunteers/staffing.ts';
	import type { Shift } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const GROUPINGS: Grouping[] = ['team', 'place', 'post'];

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/volunteers`);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const zone = $derived(workspace.summary.timezone);
	const query = createQuery(() => fetchOrganisation(workspace.id));

	const params = $derived(page.url.searchParams);
	const grouping = $derived(GROUPINGS.find((name) => name === params.get('by')) ?? 'team');
	const row = $derived(
		params.has('row') ? (params.get('row') ?? '').replace(/^none$/, '') : undefined
	);
	const day = $derived(params.get('day') ?? undefined);

	function overview(data: Organisation) {
		const now = new Date();
		const days = staffingDays(workspace.summary, data.shifts, zone);
		const matrix = coverageMatrix(data, {
			grouping,
			days,
			timeZone: zone,
			now,
			labels: {
				noTeam: $_('volunteers.teams.noTeam'),
				noPlace: $_('volunteers.coverage.noPlace')
			}
		});
		const posts = new Map(data.posts.map((post) => [post.id, post]));
		const inRow = (shift: Shift) => {
			if (row === undefined) return true;
			if (grouping === 'post') return shift.postId === row;
			if (grouping === 'team') return (shift.teamId ?? '') === row;
			const post = posts.get(shift.postId);
			const place = placeOf(post);
			return (place ? (post?.locationId ?? `free:${place}`) : '') === row;
		};
		const shown = data.shifts.filter(
			(shift) => inRow(shift) && (day === undefined || dayOf(shift.startsAt, zone) === day)
		);
		return {
			matrix,
			shown,
			gaps: understaffed(shown, now),
			rowLabel: matrix.rows.find(({ id }) => id === row)?.label
		};
	}

	const select = (nextRow: string | undefined, nextDay: string | undefined) =>
		void setParams(
			row === nextRow && day === nextDay
				? { row: undefined, day: undefined }
				: { row: nextRow === '' ? 'none' : nextRow, day: nextDay }
		);
</script>

<VolunteersPage title={$_('volunteers.coverage.title')}>
	<QueryView {query}>
		{#snippet children(data)}
			{#if data.shifts.length === 0}
				<EmptyState
					title={$_('volunteers.coverage.emptyTitle')}
					text={data.posts.length === 0
						? $_('volunteers.coverage.emptyPosts')
						: $_('volunteers.coverage.emptyShifts')}
				>
					{#snippet actions()}
						{#if data.posts.length === 0}
							<AppLink to={`${base}/teams`} class="bx--btn bx--btn--primary">
								{$_('volunteers.coverage.startPosts')}
							</AppLink>
						{:else}
							<ActionButton onclick={() => void navigate(`${base}/shifts/new`)}>
								{$_('volunteers.shift.new')}
							</ActionButton>
						{/if}
					{/snippet}
				</EmptyState>
				<Attention />
			{:else}
				{const view = $derived(overview(data))}
				{const total = $derived(view.matrix.total)}
				<p
					class={['verdict', total.missing > 0 ? 'short' : 'enough']}
					data-testid="coverage-verdict"
				>
					{#if total.missing > 0}
						<WarningAltFilled size={32} aria-hidden="true" />
						<span>
							<strong>
								{$_('volunteers.coverage.short', { values: { count: total.missing } })}
							</strong>
							<span>
								{$_('volunteers.coverage.shortDetail', {
									values: {
										shifts: understaffed(data.shifts, new Date()).length,
										hours: hoursText(total.hoursToFill, lang)
									}
								})}
							</span>
						</span>
					{:else}
						<CheckmarkFilled size={32} aria-hidden="true" />
						<span>
							<strong>{$_('volunteers.coverage.enough')}</strong>
							<span>
								{$_('volunteers.coverage.enoughDetail', { values: { count: total.shifts } })}
							</span>
						</span>
					{/if}
				</p>
				<Attention />

				<section aria-labelledby="where-title">
					<div class="heading">
						<h2 id="where-title">{$_('volunteers.coverage.where')}</h2>
						<Segmented
							label={$_('volunteers.coverage.groupBy')}
							options={GROUPINGS.map((name) => ({
								value: name,
								label: $_(`volunteers.coverage.by.${name}`)
							}))}
							value={grouping}
							onchange={(name) =>
								void setParams({ by: name === 'team' ? undefined : name, row: undefined })}
							testid="coverage-grouping"
						/>
					</div>
					<CoverageMatrix
						matrix={view.matrix}
						caption={$_('volunteers.coverage.caption')}
						head={$_(`volunteers.coverage.head.${grouping}`)}
						selected={{ row, day }}
						onselect={select}
					/>
				</section>

				<section aria-labelledby="gaps-title" data-testid="coverage-gaps">
					<div class="heading">
						<h2 id="gaps-title">
							{$_('volunteers.coverage.gaps', { values: { count: view.gaps.length } })}
							{#if row !== undefined || day}
								<span class="scope">
									{[view.rowLabel, day ? dayLabel(day, lang, 'short') : '']
										.filter(Boolean)
										.join(', ')}
								</span>
							{/if}
						</h2>
						{#if row !== undefined || day}
							<ActionButton
								kind="ghost"
								size="small"
								write={false}
								onclick={() => select(row, day)}
							>
								{$_('volunteers.coverage.showAll')}
							</ActionButton>
						{/if}
					</div>
					{#if view.gaps.length === 0}
						<p class="muted">{$_('volunteers.coverage.noGap')}</p>
					{:else}
						<ShiftRows shifts={view.gaps} posts={data.posts} withDay={!day}>
							{#snippet action(shift)}
								<AppLink
									to={`${base}/shifts/${shift.id}#assign`}
									class="bx--btn bx--btn--sm bx--btn--tertiary"
								>
									{$_('volunteers.assign.action')}
									<span class="bx--visually-hidden">: {shift.postName}</span>
								</AppLink>
							{/snippet}
						</ShiftRows>
					{/if}
				</section>

				{#if day && view.shown.length > 0}
					{const used = $derived(new Set(view.shown.map(({ postId }) => postId)))}
					<section aria-labelledby="slices-title">
						<div class="heading">
							<h2 id="slices-title">{$_('volunteers.coverage.slices')}</h2>
						</div>
						<CoverageSlices
							{day}
							label={$_('volunteers.coverage.slices')}
							posts={data.posts.filter(({ id }) => used.has(id))}
							teams={data.teams}
						/>
					</section>
				{/if}
			{/if}
		{/snippet}
	</QueryView>
</VolunteersPage>

<style>
	.verdict {
		display: flex;
		gap: 1rem;
		align-items: center;
		margin: 0;
	}
	.verdict > span {
		display: flex;
		flex-direction: column;
	}
	.verdict strong {
		font-size: 1.5rem;
		font-weight: 400;
		line-height: 1.25;
	}
	.verdict :global(svg) {
		flex: none;
		fill: var(--cds-support-success, #24a148);
	}
	.short :global(svg) {
		fill: var(--cds-support-error, #da1e28);
	}
	section {
		margin-block: 2rem;
	}
	.heading {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		margin-bottom: 0.75rem;
	}
	h2 {
		margin: 0;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.scope {
		color: var(--cds-text-secondary, #525252);
		font-size: 1rem;
		font-weight: 400;
	}
	.muted {
		color: var(--cds-text-secondary, #525252);
	}
</style>
