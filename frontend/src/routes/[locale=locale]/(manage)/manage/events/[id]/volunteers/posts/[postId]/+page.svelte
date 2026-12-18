<script lang="ts">
	/** Un poste : ses créneaux et leur couverture, puis sa description. */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { deleteVolunteerPost } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchShifts } from '#lib/volunteers/api.ts';
	import { volunteerErrors } from '#lib/volunteers/errors.ts';
	import NotFoundNotice from '#lib/volunteers/NotFoundNotice.svelte';
	import { fetchPostEditor } from '#lib/volunteers/post-data.ts';
	import PostForm from '#lib/volunteers/PostForm.svelte';
	import ShiftRows from '#lib/volunteers/ShiftRows.svelte';
	import type { Post } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/volunteers`);
	const postId = $derived(page.params.postId ?? '');
	const query = createQuery(async () => {
		const [id, wanted] = [workspace.id, postId];
		const [editor, shifts] = await Promise.all([fetchPostEditor(id), fetchShifts(id)]);
		return { ...editor, shifts: shifts.filter((shift) => shift.postId === wanted) };
	});
	const post = $derived(query.data?.posts.find(({ id }) => id === postId));

	async function destroy(target: Post) {
		if (!(await confirmDeletion(target.name))) return;
		try {
			await api(deleteVolunteerPost(target.id));
			notifySuccess($_('volunteers.posts.deleted', { values: { name: target.name } }));
			await navigate(`${base}/teams`);
		} catch (error) {
			volunteerErrors.notify(error);
		}
	}
</script>

<VolunteersPage
	title={post?.name ?? $_('volunteers.posts.edit')}
	crumbs={[{ label: $_('volunteers.nav.teams'), to: '/volunteers/teams' }]}
>
	<QueryView {query}>
		{#snippet children(data)}
			{#if !post}
				<NotFoundNotice />
			{:else}
				<section aria-labelledby="shifts-title">
					<div class="head">
						<h2 id="shifts-title">
							{$_('volunteers.posts.shiftsTitle', { values: { count: data.shifts.length } })}
						</h2>
						{#if !workspace.readonly}
							<div class="links">
								<ActionButton
									size="small"
									onclick={() => void navigate(`${base}/shifts/new?post=${post.id}`)}
								>
									{$_('volunteers.shift.new')}
								</ActionButton>
								<ActionButton
									kind="tertiary"
									size="small"
									onclick={() => void navigate(`${base}/shifts/new?post=${post.id}&mode=series`)}
								>
									{$_('volunteers.series.title')}
								</ActionButton>
							</div>
						{/if}
					</div>
					{#if data.shifts.length === 0}
						<p class="muted">{$_('volunteers.posts.noShift')}</p>
					{:else}
						<ShiftRows
							shifts={[...data.shifts].sort(
								(a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt)
							)}
							posts={data.posts}
							withDay
						/>
					{/if}
				</section>
				<ReadOnly>
					<section aria-labelledby="edit-title">
						<h2 id="edit-title">{$_('volunteers.posts.edit')}</h2>
						{#key post.version}
							<PostForm
								{post}
								teams={data.teams}
								locations={data.locations}
								onsaved={async () => {
									notifySuccess($_('volunteers.posts.saved'));
									await query.reload();
								}}
								onreload={() => query.reload()}
							/>
						{/key}
					</section>
					<section aria-labelledby="delete-title">
						<h2 id="delete-title">{$_('volunteers.posts.deleteTitle')}</h2>
						<p class="muted">{$_('volunteers.posts.deleteText')}</p>
						<ActionButton
							kind="danger-tertiary"
							size="field"
							onclick={() => void destroy(post)}
							testid="post-delete"
						>
							{$_('volunteers.posts.delete')}
						</ActionButton>
					</section>
				</ReadOnly>
			{/if}
		{/snippet}
	</QueryView>
</VolunteersPage>

<style>
	section {
		max-width: 60rem;
		margin-bottom: 2.5rem;
	}
	.head {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		margin-bottom: 0.75rem;
	}
	h2 {
		font-size: 1.25rem;
		font-weight: 600;
	}
	section > h2 {
		margin-bottom: 0.75rem;
	}
	.links {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	.muted {
		margin-bottom: 0.75rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
