<script lang="ts">
	/**
	 * Mise en page d'un évènement public : lit l'évènement une fois, le partage avec ses pages,
	 * affiche ses rubriques, et précharge son programme pour le hors ligne (FS HL-05 a).
	 */
	import { untrack, type Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api, NotFoundError } from '#lib/api/errors.ts';
	import { getPublicEvent } from '#lib/api/generated/endpoints/event/event.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { splitLocale } from '#lib/i18n/index.ts';
	import { isOnline } from '#lib/offline/network.svelte.ts';
	import { runPreload } from '#lib/offline/preload.svelte.ts';
	import { setEventContext } from '#lib/site/event-context.ts';
	import EventNav from '#lib/site/EventNav.svelte';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import type { PublicEvent } from '#lib/site/types.ts';

	let { children }: { children: Snippet } = $props();

	const slug = $derived(page.params.slug ?? '');
	const query = createQuery(() => api(getPublicEvent(slug)));
	const event = $derived(query.data);

	setEventContext({
		get event() {
			// Les pages ne sont rendues qu'une fois l'évènement lu.
			return query.data as PublicEvent;
		}
	});

	const loadedSlug = $derived(event?.slug);
	$effect(() => {
		const current = loadedSlug;
		// Hors suivi : `runPreload` lit et écrit son propre état réactif.
		untrack(() => {
			if (current && isOnline()) void runPreload('public-event', { slug: current });
		});
	});
</script>

<!-- Seuls le chargement et l'erreur passent par QueryView : la page affiche les données. -->
{#snippet nothing()}{/snippet}

{#if query.error instanceof NotFoundError}
	<Page title={$_('site.event.notFound')}>
		<p class="missing">{$_('site.event.notFoundText')}</p>
		<LinkButton to="/">{$_('site.event.all')}</LinkButton>
	</Page>
{:else if event && event.slug === slug}
	<EventNav {event} path={splitLocale(page.url.pathname).path} />
	{@render children()}
{:else}
	<QueryView {query} children={nothing} />
{/if}

<style>
	.missing {
		margin-bottom: 1rem;
	}
</style>
