<script lang="ts">
	/** Devenir bénévole (FS BEN-01 à BEN-05). */
	import { _ } from 'svelte-i18n';
	import { PAGE_SIZE } from '#lib/account/pages.ts';
	import type { MyVolunteering } from '#lib/account/types.ts';
	import { api } from '#lib/api/errors.ts';
	import {
		listMyVolunteering,
		listPublicVolunteerPosts
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { session as auth } from '#lib/session/session.svelte.ts';
	import { getEventContext } from '#lib/site/event-context.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import OwnLink from '#lib/site/OwnLink.svelte';
	import Panel from '#lib/site/Panel.svelte';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import type { PublicVolunteerPost } from '#lib/site/types.ts';
	import VolunteerForm from '#lib/site/VolunteerForm.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import LoadingState from '#lib/ui/states/LoadingState.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const context = getEventContext();
	const event = $derived(context.event);

	const posts = createQuery(async () =>
		event.volunteerApplicationsOpen
			? collection<PublicVolunteerPost>(await api(listPublicVolunteerPosts(event.slug))).member
			: []
	);

	/** Ma candidature en cours à cet évènement : on y mène au lieu d'en demander une autre. */
	const mine = createQuery(async () => {
		if (!auth.authenticated) return undefined;
		const id = event.id;
		try {
			const data = await api(listMyVolunteering({ page: 1, itemsPerPage: PAGE_SIZE }));
			return collection<MyVolunteering>(data).member.find(
				({ eventId, status }) => eventId === id && status !== 'declined' && status !== 'withdrawn'
			);
		} catch {
			// Lecture de confort : sans elle, le formulaire reste utilisable et l'API tranche.
			return undefined;
		}
	});
</script>

<Page
	title={$_('public.volunteer.title')}
	subtitle={event.name}
	breadcrumb={[
		{ label: $_('site.home.title'), to: '/' },
		{ label: event.name, to: `/e/${event.slug}` },
		{ label: $_('site.nav.volunteer') }
	]}
>
	{#if !event.volunteerApplicationsOpen}
		<EmptyState title={$_('public.volunteer.closed')} text={$_('public.volunteer.closedText')}>
			{#snippet actions()}
				<LinkButton to={`/e/${event.slug}`} kind="tertiary">{$_('site.event.back')}</LinkButton>
			{/snippet}
		</EmptyState>
	{:else if mine.data}
		<Panel title={$_('public.volunteer.already')} testid="volunteer-already">
			<p>{$_(`public.volunteering.status.${mine.data.status}`)}</p>
			<OwnLink kind="volunteering" id={mine.data.id} />
		</Panel>
	{:else if auth.authenticated && mine.pending}
		<LoadingState />
	{:else}
		<p class="intro">{$_('public.volunteer.intro')}</p>
		<TimezoneNotice timeZone={event.timezone} at={event.startsAt} />
		<QueryView query={posts}>
			{#snippet children(list)}
				{#key auth.authenticated}
					<VolunteerForm {event} posts={list} />
				{/key}
			{/snippet}
		</QueryView>
	{/if}
</Page>

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 0.5rem;
	}
</style>
