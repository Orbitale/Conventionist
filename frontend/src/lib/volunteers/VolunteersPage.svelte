<script lang="ts">
	/** Gabarit d'une page du bénévolat : titre, fil d'Ariane, pages de la section selon le rôle. */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import EventPage from '#lib/events/EventPage.svelte';
	import LinkBar from '#lib/events/LinkBar.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { splitLocale } from '#lib/i18n/index.ts';
	import AccessDenied from '#lib/session/AccessDenied.svelte';
	import type { Crumb } from '#lib/ui/page-context.svelte.ts';
	import { currentVolunteerSection, VOLUNTEER_SECTIONS } from './sections.ts';

	let {
		title,
		subtitle = undefined,
		crumbs = [],
		managerOnly = false,
		fullWidth = false,
		actions = undefined,
		children: content
	}: {
		title: string;
		subtitle?: string | undefined;
		/** Entre « Bénévolat » et la page courante ; `to` relatif à l'évènement. */
		crumbs?: Crumb[];
		managerOnly?: boolean;
		fullWidth?: boolean;
		actions?: Snippet;
		children: Snippet;
	} = $props();

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}`);
	const relative = $derived(splitLocale(page.url.pathname).path.slice(base.length));
	const denied = $derived(managerOnly && !workspace.manager);
	const items = $derived(
		VOLUNTEER_SECTIONS.filter((item) => workspace.manager || !item.managerOnly).map((item) => ({
			to: base + item.path,
			label: $_(
				item.path === '/volunteers/people' && !workspace.manager
					? 'volunteers.nav.peopleLead'
					: item.label
			)
		}))
	);
	const allCrumbs = $derived<Crumb[]>(
		relative === '/volunteers'
			? []
			: [{ label: $_('volunteers.tab'), to: '/volunteers' }, ...crumbs]
	);
</script>

{#if denied}
	<!-- Cette page porte déjà son titre : pas de second h1 (A11Y-02). -->
	<AccessDenied />
{:else}
	<EventPage {title} {subtitle} crumbs={allCrumbs} {fullWidth} {...actions ? { actions } : {}}>
		<div class="section-nav">
			<LinkBar
				variant="pages"
				label={$_('volunteers.nav.label')}
				{items}
				current={base + currentVolunteerSection(relative)}
				testid="volunteers-nav"
			/>
		</div>
		{@render content()}
	</EventPage>
{/if}

<style>
	@media print {
		.section-nav {
			display: none;
		}
	}
</style>
