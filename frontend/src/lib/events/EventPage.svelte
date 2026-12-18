<script lang="ts">
	/**
	 * Gabarit d'une page d'évènement : titre, fil d'Ariane, navigation
	 * de la section.
	 *
	 *     <EventPage title={$_('schedule.title')} section="schedule">…</EventPage>
	 *
	 * `EventLayout` n'affiche une page que si son onglet est ouvert au compte ; une page ouverte aux
	 * responsables d'équipe (bénévolat) lit `useEvent().summary`, jamais `event`.
	 */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { splitLocale } from '#lib/i18n/index.ts';
	import type { Crumb } from '#lib/ui/page-context.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import LinkBar from './LinkBar.svelte';
	import { currentSectionPage, EVENT_SECTIONS, type EventSection } from './sections.ts';
	import { useEvent } from './workspace.svelte.ts';

	let {
		title,
		subtitle = undefined,
		section = undefined,
		crumbs = [],
		fullWidth = false,
		actions = undefined,
		children: content
	}: {
		title: string;
		subtitle?: string | undefined;
		section?: EventSection;
		/** Entre l'évènement et la page courante ; `to` relatif à l'évènement (`/schedule`). */
		crumbs?: Crumb[];
		fullWidth?: boolean;
		actions?: Snippet;
		children: Snippet;
	} = $props();

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}`);
	const relative = $derived(splitLocale(page.url.pathname).path.slice(base.length) || '/');
	const breadcrumb = $derived<Crumb[]>([
		{ label: $_('events.list.title'), to: '/manage/events' },
		{ label: workspace.summary.name, ...(relative === '/' ? {} : { to: base }) },
		...crumbs.map((crumb) => (crumb.to ? { ...crumb, to: base + crumb.to } : crumb)),
		...(relative === '/' ? [] : [{ label: title }])
	]);
</script>

<Page
	{title}
	{...subtitle ? { subtitle } : {}}
	{breadcrumb}
	{fullWidth}
	{...actions ? { actions } : {}}
>
	{#if section}
		<LinkBar
			variant="pages"
			label={$_(`events.sections.${section}`)}
			items={EVENT_SECTIONS[section].map((item) => ({
				to: base + item.path,
				label: $_(item.label)
			}))}
			current={base + (currentSectionPage(EVENT_SECTIONS[section], relative) ?? '')}
			testid="section-nav"
		/>
	{/if}
	{@render content()}
</Page>
