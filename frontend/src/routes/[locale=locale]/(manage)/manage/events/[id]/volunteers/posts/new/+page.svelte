<script lang="ts">
	/** Nouveau poste ; l'étape suivante, ses créneaux, est proposée aussitôt. */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchPostEditor } from '#lib/volunteers/post-data.ts';
	import PostForm from '#lib/volunteers/PostForm.svelte';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
	const query = createQuery(() => fetchPostEditor(workspace.id));
</script>

<VolunteersPage
	title={$_('volunteers.posts.new')}
	crumbs={[{ label: $_('volunteers.nav.teams'), to: '/volunteers/teams' }]}
>
	<QueryView {query}>
		{#snippet children(data)}
			<ReadOnly>
				<PostForm
					teams={data.teams}
					locations={data.locations}
					teamId={page.url.searchParams.get('team') ?? ''}
					onsaved={async (post) => {
						notifySuccess(
							$_('volunteers.posts.created', { values: { name: post.name } }),
							$_('volunteers.posts.createdNext')
						);
						await navigate(`/manage/events/${workspace.id}/volunteers/posts/${post.id}`);
					}}
				/>
			</ReadOnly>
		{/snippet}
	</QueryView>
</VolunteersPage>
