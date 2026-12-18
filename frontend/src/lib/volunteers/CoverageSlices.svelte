<script lang="ts">
	/**
	 * Couverture d'un jour en tranches de 30 minutes, par poste (FS BENO-04). Les tranches voisines
	 * de même besoin et même effectif sont réunies ; besoins et effectifs viennent de l'API.
	 */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getVolunteerCoverage } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import type { VolunteerCoverageJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { timeRange } from '#lib/schedule/days.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { mergeSlices, type Segment } from './staffing.ts';
	import Timeline, { type TimelineGroup } from './Timeline.svelte';
	import type { Post, Team } from './types.ts';

	let {
		day,
		label,
		posts,
		teams
	}: {
		day: string;
		label: string;
		/** Postes à montrer (déjà filtrés). */
		posts: readonly Post[];
		teams: readonly Team[];
	} = $props();

	type Row = Segment & { id: string };

	const workspace = useEvent();
	const zone = $derived(workspace.summary.timezone);
	const query = createQuery(() => api(getVolunteerCoverage(workspace.id, { day })));

	function groupsOf({ slices }: VolunteerCoverageJsonld): TimelineGroup<Row>[] {
		return [...teams, undefined]
			.map((team) => ({
				id: team?.id ?? 'none',
				label: team?.name ?? $_('volunteers.teams.noTeam'),
				color: team?.color,
				rows: posts
					.filter((post) => (post.teamId ?? undefined) === team?.id)
					.map((post) => ({
						id: post.id,
						label: post.name,
						items: mergeSlices(slices.filter(({ postId }) => postId === post.id)).map(
							(segment, index) => ({ ...segment, id: `${post.id}-${index}` })
						)
					}))
					.filter(({ items }) => items.length > 0)
			}))
			.filter(({ rows }) => rows.length > 0);
	}
</script>

<QueryView {query}>
	{#snippet children(data)}
		{const groups = $derived(groupsOf(data))}
		{#if groups.length > 0}
			<Timeline {groups} {day} timeZone={zone} {label} laneHeight={2.5}>
				{#snippet item(segment)}
					<div class={['segment', { short: segment.filled < segment.needed }]}>
						<span class="bx--visually-hidden">{timeRange(segment, zone)} : </span>
						<strong>{segment.filled}/{segment.needed}</strong>
						{#if segment.filled < segment.needed}
							<span>
								{$_('volunteers.staffing.missing', {
									values: { count: segment.needed - segment.filled }
								})}
							</span>
						{/if}
					</div>
				{/snippet}
			</Timeline>
		{/if}
	{/snippet}
</QueryView>

<style>
	.segment {
		display: flex;
		gap: 0.375rem;
		align-items: center;
		height: 100%;
		padding-inline: 0.375rem;
		overflow: hidden;
		border-left: 3px solid var(--cds-support-success, #24a148);
		background: var(--cds-layer-01, #f4f4f4);
		font-size: 0.75rem;
		white-space: nowrap;
	}
	.short {
		border: 1px solid var(--cds-support-error, #da1e28);
		border-left-width: 3px;
	}
	@container (max-width: 7rem) {
		.segment > span:last-child:not(.bx--visually-hidden) {
			display: none;
		}
	}
</style>
