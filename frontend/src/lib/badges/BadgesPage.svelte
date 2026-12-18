<script lang="ts">
	/** Gabarit d'une page de badges : réservée aux gestionnaires (FS §3.2). */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import EventPage from '#lib/events/EventPage.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { splitLocale } from '#lib/i18n/index.ts';
	import AccessDenied from '#lib/session/AccessDenied.svelte';
	import type { Crumb } from '#lib/ui/page-context.svelte.ts';

	let {
		title,
		subtitle = undefined,
		crumbs = [],
		actions = undefined,
		children: content
	}: {
		title: string;
		subtitle?: string | undefined;
		crumbs?: Crumb[];
		actions?: Snippet;
		children: Snippet;
	} = $props();

	const workspace = useEvent();
	const root = $derived(splitLocale(page.url.pathname).path.endsWith('/badges'));
</script>

{#if workspace.manager}
	<EventPage
		{title}
		{subtitle}
		crumbs={root ? [] : [{ label: $_('badges.tab'), to: '/badges' }, ...crumbs]}
		{...actions ? { actions } : {}}
	>
		{@render content()}
	</EventPage>
{:else}
	<!-- Cette page porte déjà son titre : pas de second h1 (A11Y-02). -->
	<AccessDenied />
{/if}
