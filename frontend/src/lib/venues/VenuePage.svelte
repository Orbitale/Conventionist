<script lang="ts">
	/**
	 * Gabarit d'une page d'un lieu : lit le lieu (`getVenue` — un compte qui ne le gère pas reçoit
	 * 404, donc « introuvable »), pose le titre, le fil d'Ariane et la navigation entre les pages
	 * du lieu (informations, agencement, plans, gestionnaires, organisateurs, journal).
	 */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getVenue } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { VenueForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import RequireRight from '#lib/session/RequireRight.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import type { Crumb } from '#lib/ui/page-context.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	type Section = 'info' | 'locations' | 'maps' | 'managers' | 'organizers' | 'journal';
	const SECTIONS: Array<{ id: Section; path: string }> = [
		{ id: 'info', path: '' },
		{ id: 'locations', path: '/locations' },
		{ id: 'maps', path: '/maps' },
		{ id: 'managers', path: '/managers' },
		{ id: 'organizers', path: '/organizers' },
		{ id: 'journal', path: '/journal' }
	];

	let {
		venueId,
		section,
		title = undefined,
		crumbs = [],
		fullWidth = false,
		actions: venueActions = undefined,
		children: content
	}: {
		venueId: string;
		section: Section;
		/** Titre de la page ; par défaut le nom du lieu (informations) ou celui de la section. */
		title?: string;
		/** Fil d'Ariane après la section (page d'un plan…). */
		crumbs?: Crumb[];
		fullWidth?: boolean;
		actions?: Snippet<[VenueForManagerJsonld]>;
		children: Snippet<[VenueForManagerJsonld, () => Promise<void>]>;
	} = $props();

	const query = createQuery(() => api(getVenue(venueId)));
	const base = $derived(`/manage/venues/${venueId}`);
	const sectionTitle = $derived($_(`venues.sections.${section}`));
	const sectionPath = $derived(base + (SECTIONS.find((item) => item.id === section)?.path ?? ''));
	const breadcrumb = $derived<Crumb[]>([
		{ label: $_('venues.list.title'), to: '/manage/venues' },
		...(query.data
			? [
					section === 'info' && crumbs.length === 0
						? { label: query.data.name }
						: { label: query.data.name, to: base }
				]
			: []),
		...(section === 'info'
			? []
			: [crumbs.length === 0 ? { label: sectionTitle } : { label: sectionTitle, to: sectionPath }]),
		...crumbs
	]);
</script>

<RequireRight right="venues">
	<Page
		title={title ?? (section === 'info' ? (query.data?.name ?? sectionTitle) : sectionTitle)}
		subtitle={section === 'info' && !title ? undefined : query.data?.name}
		{breadcrumb}
		{fullWidth}
	>
		{#snippet actions()}
			{#if query.data && venueActions}{@render venueActions(query.data)}{/if}
		{/snippet}
		<QueryView {query}>
			{#snippet children(venue)}
				<nav class="venue-nav" aria-label={$_('venues.nav.label')} data-testid="venue-nav">
					<ul>
						{#each SECTIONS as item (item.id)}
							<li>
								<AppLink
									to={base + item.path}
									current={item.id === section && crumbs.length === 0}
									class={item.id === section ? 'active' : ''}
								>
									{$_(`venues.sections.${item.id}`)}
								</AppLink>
							</li>
						{/each}
					</ul>
				</nav>
				{@render content(venue, () => query.reload())}
			{/snippet}
		</QueryView>
	</Page>
</RequireRight>

<style>
	.venue-nav {
		margin-bottom: 1.5rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	ul {
		display: flex;
		flex-wrap: wrap;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.venue-nav :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 2.5rem;
		padding: 0 1rem;
		border-bottom: 2px solid transparent;
		color: var(--cds-text-secondary, #525252);
		text-decoration: none;
	}
	.venue-nav :global(a:hover) {
		color: var(--cds-text-primary, #161616);
		border-bottom-color: var(--cds-border-strong, #8d8d8d);
	}
	.venue-nav :global(a.active) {
		border-bottom-color: var(--cds-interactive, #0f62fe);
		color: var(--cds-text-primary, #161616);
		font-weight: 600;
	}
	.venue-nav :global(a:focus-visible) {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
</style>
