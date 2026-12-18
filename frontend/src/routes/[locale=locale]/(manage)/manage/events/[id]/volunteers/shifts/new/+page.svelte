<script lang="ts">
	/** Nouveau créneau bénévole : un seul, une série, ou à partir d'une séance du programme. */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate, setParams } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { dayOf } from '#lib/schedule/days.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchLinkableSessions, fetchPosts, fetchTeams } from '#lib/volunteers/api.ts';
	import FromSessionForm from '#lib/volunteers/FromSessionForm.svelte';
	import Segmented from '#lib/volunteers/Segmented.svelte';
	import SeriesForm from '#lib/volunteers/SeriesForm.svelte';
	import ShiftForm from '#lib/volunteers/ShiftForm.svelte';
	import type { Shift } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const MODES = ['single', 'series', 'session'] as const;

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/volunteers`);
	const params = $derived(page.url.searchParams);
	const day = $derived(params.get('day') ?? undefined);
	const postId = $derived(params.get('post') ?? '');
	const mode = $derived(MODES.find((name) => name === params.get('mode')) ?? 'single');

	const query = createQuery(async () => {
		const id = workspace.id;
		const [teams, posts, sessions] = await Promise.all([
			fetchTeams(id),
			fetchPosts(id),
			fetchLinkableSessions(id)
		]);
		return { teams, posts, sessions };
	});

	async function saved(shift: Shift) {
		notifySuccess($_('volunteers.shift.created', { values: { post: shift.postName } }));
		await navigate(`${base}/shifts/${shift.id}`);
	}
	async function created(count: number, days: string[]) {
		notifySuccess($_('volunteers.series.created', { values: { count } }));
		await navigate(`${base}/planning?day=${[...days].sort()[0] ?? ''}`);
	}
</script>

<VolunteersPage
	title={$_('volunteers.shift.new')}
	crumbs={[{ label: $_('volunteers.nav.planning'), to: '/volunteers/planning' }]}
>
	<QueryView
		{query}
		isEmpty={(data) => data.posts.length === 0}
		emptyTitle={$_('volunteers.shift.noPostTitle')}
		emptyText={$_('volunteers.coverage.emptyPosts')}
	>
		{#snippet emptyActions()}
			<ActionButton onclick={() => void navigate(`${base}/posts/new`)}>
				{$_('volunteers.posts.new')}
			</ActionButton>
		{/snippet}
		{#snippet children(data)}
			<div class="mode">
				<Segmented
					label={$_('volunteers.shift.mode')}
					options={MODES.filter((name) => name !== 'session' || data.sessions.length > 0).map(
						(name) => ({ value: name, label: $_(`volunteers.shift.modes.${name}`) })
					)}
					value={mode}
					onchange={(next) => void setParams({ mode: next === 'single' ? undefined : next })}
					testid="shift-mode"
				/>
			</div>
			<ReadOnly>
				{#if mode === 'series'}
					<SeriesForm
						posts={data.posts}
						teams={data.teams}
						{postId}
						{day}
						oncreated={(result, days) => created(result.created.length, days)}
					/>
				{:else if mode === 'session' && data.sessions.length > 0}
					<FromSessionForm
						posts={data.posts}
						teams={data.teams}
						sessions={data.sessions}
						{postId}
						sessionId={params.get('session') ?? ''}
						onsaved={saved}
					/>
				{:else}
					<ShiftForm
						posts={data.posts}
						teams={data.teams}
						sessions={data.sessions}
						{postId}
						day={day ?? dayOf(workspace.summary.startsAt, workspace.summary.timezone)}
						onsaved={saved}
					/>
				{/if}
			</ReadOnly>
		{/snippet}
	</QueryView>
</VolunteersPage>

<style>
	.mode {
		margin-bottom: 1.5rem;
	}
</style>
