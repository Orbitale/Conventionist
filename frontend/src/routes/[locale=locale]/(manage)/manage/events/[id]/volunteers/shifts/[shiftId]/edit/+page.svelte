<script lang="ts">
	/** Modifier un créneau : le déplacer, changer de poste ou de besoin (FS BENO-02). */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import {
		fetchLinkableSessions,
		fetchPosts,
		fetchShift,
		fetchTeams
	} from '#lib/volunteers/api.ts';
	import NotFoundNotice from '#lib/volunteers/NotFoundNotice.svelte';
	import ShiftForm from '#lib/volunteers/ShiftForm.svelte';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
	const shiftId = $derived(page.params.shiftId ?? '');
	const query = createQuery(async () => {
		const [id, wanted] = [workspace.id, shiftId];
		const [shift, teams, posts, sessions] = await Promise.all([
			fetchShift(id, wanted),
			fetchTeams(id),
			fetchPosts(id),
			fetchLinkableSessions(id)
		]);
		return { shift, teams, posts, sessions };
	});
	const target = $derived(`/manage/events/${workspace.id}/volunteers/shifts/${shiftId}`);
</script>

<VolunteersPage
	title={$_('volunteers.shift.edit')}
	crumbs={[
		{ label: $_('volunteers.nav.planning'), to: '/volunteers/planning' },
		{ label: $_('volunteers.shift.title'), to: `/volunteers/shifts/${shiftId}` }
	]}
>
	<QueryView {query}>
		{#snippet children(data)}
			{const shift = $derived(data.shift)}
			{#if shift}
				<ReadOnly>
					{#key `${shift.id}-${shift.version}`}
						<ShiftForm
							{shift}
							posts={data.posts}
							teams={data.teams}
							sessions={data.sessions}
							onsaved={async () => {
								notifySuccess($_('volunteers.shift.saved'));
								await navigate(target);
							}}
							onreload={() => query.reload()}
						/>
					{/key}
				</ReadOnly>
			{:else}
				<NotFoundNotice />
			{/if}
		{/snippet}
	</QueryView>
</VolunteersPage>
