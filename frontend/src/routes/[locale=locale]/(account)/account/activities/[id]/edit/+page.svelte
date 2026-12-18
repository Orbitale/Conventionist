<script lang="ts">
	/** Modifier une activité (FS PROP-02, PROP-14). */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { getActivity } from '#lib/api/generated/endpoints/activity/activity.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import ActivityEdit from '#lib/activities/ActivityEdit.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const id = $derived(page.params.id ?? '');
	const query = createQuery(() => api(getActivity(id)));
</script>

<Page
	title={$_('activities.edit.title')}
	subtitle={query.data?.name}
	breadcrumb={[
		{ label: $_('account.nav.activities'), to: '/account/activities' },
		{ label: query.data?.name ?? '…', to: `/account/activities/${id}` },
		{ label: $_('activities.edit.title') }
	]}
>
	<QueryView {query}>
		{#snippet children(activity)}
			<ActivityEdit {activity} onreload={() => query.reload()} />
		{/snippet}
	</QueryView>
</Page>
