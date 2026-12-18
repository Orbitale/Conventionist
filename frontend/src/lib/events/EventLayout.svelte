<script lang="ts">
	/**
	 * Cadre des pages d'un évènement (FS P-2) : lit l'évènement une fois, affiche son nom, ses dates,
	 * ses états et les onglets (fragments de `src/lib/manage/menu/event-tabs/`), et fournit le tout
	 * aux pages par `useEvent()`. Un compte sans rôle sur cet évènement reçoit 404 : « introuvable ».
	 */
	import { InlineNotification } from 'carbon-components-svelte';
	import type { Snippet } from 'svelte';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { getEvent, getEventContext } from '#lib/api/generated/endpoints/event/event.ts';
	import type {
		EventContextJsonld,
		EventForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE, splitLocale } from '#lib/i18n/index.ts';
	import { eventTabs } from '#lib/manage/menu/index.ts';
	import AccessDenied from '#lib/session/AccessDenied.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { activeRoute } from '#lib/ui/shell/nav.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import EventTags from './EventTags.svelte';
	import LinkBar from './LinkBar.svelte';
	import { provideEvent } from './workspace.svelte.ts';

	let { eventId, children: content }: { eventId: string; children: Snippet } = $props();

	type Loaded = { summary: EventContextJsonld; event: EventForManagerJsonld | undefined };

	const isManager = (summary: EventContextJsonld) =>
		summary.roles.includes('manager') || session.can('instance');

	let updated = $state.raw<EventForManagerJsonld>();
	const query = createQuery<Loaded>(async () => {
		const id = eventId;
		const summary = await api(getEventContext(id));
		const event = isManager(summary) ? await api(getEvent(id)) : undefined;
		updated = undefined;
		return { summary, event };
	});

	const event = $derived(updated ?? query.data?.event);

	provideEvent({
		get id() {
			return eventId;
		},
		get summary() {
			if (!query.data) throw new Error('Évènement non chargé.');
			return query.data.summary;
		},
		get event() {
			if (!event) throw new Error('Évènement réservé à ses gestionnaires.');
			return event;
		},
		get manager() {
			return query.data ? isManager(query.data.summary) : false;
		},
		get teamLead() {
			return query.data?.summary.roles.includes('team_lead') ?? false;
		},
		get readonly() {
			return (event ?? query.data?.summary)?.status === 'archived';
		},
		set(next) {
			updated = next;
		},
		reload: () => query.reload()
	});

	const path = $derived(splitLocale(page.url.pathname).path);

	/** Onglets selon les rôles sur CET évènement, et non « gère au moins un évènement ». */
	function tabsFor({ summary }: Loaded) {
		return eventTabs(eventId, (right) => {
			if (isManager(summary)) return true;
			return right === 'events' && summary.roles.includes('team_lead');
		});
	}

	const dates = (item: { startsAt: string; endsAt: string; timezone: string }) =>
		$_('events.dates', {
			values: {
				start: formatDateTime(item.startsAt, $locale ?? DEFAULT_LOCALE, item.timezone),
				end: formatDateTime(item.endsAt, $locale ?? DEFAULT_LOCALE, item.timezone)
			}
		});
</script>

<QueryView {query}>
	{#snippet children(data)}
		{const shown = $derived(event ?? data.summary)}
		{const tabs = $derived(tabsFor(data))}
		{const current = $derived(activeRoute(tabs, path))}
		{#if tabs.length === 0}
			<AccessDenied />
		{:else}
			<div class="event-bar" data-testid="event-bar">
				<div class="identity">
					<AppLink to={`/manage/events/${eventId}`} class="event-name">{shown.name}</AppLink>
					<span class="dates">{dates(shown)}</span>
				</div>
				<EventTags event={shown} />
			</div>
			<LinkBar
				label={$_('events.tabs.label')}
				items={tabs.map((tab) => ({ to: tab.route, label: $_(tab.label) }))}
				{current}
				testid="event-tabs"
			/>
			{#if shown.status === 'archived'}
				<div class="archived" data-testid="event-archived">
					<InlineNotification
						kind="info"
						lowContrast
						hideCloseButton
						title={$_('events.archived.title')}
						subtitle={$_('events.archived.text')}
						statusIconDescription={$_('events.icons.info')}
					/>
				</div>
			{/if}
			{#if current}<div class="content">{@render content()}</div>{:else}<AccessDenied />{/if}
		{/if}
	{/snippet}
</QueryView>

<style>
	.event-bar {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1.5rem;
		align-items: center;
		justify-content: space-between;
		margin-block: 0.5rem;
	}
	.identity {
		display: flex;
		flex-wrap: wrap;
		gap: 0 1rem;
		align-items: baseline;
		min-width: 0;
	}
	.identity :global(.event-name) {
		display: inline-flex;
		align-items: center;
		min-height: 1.5rem;
		color: var(--cds-text-primary, #161616);
		font-size: 1.125rem;
		font-weight: 600;
		text-decoration: none;
		overflow-wrap: anywhere;
	}
	.identity :global(.event-name:hover) {
		text-decoration: underline;
	}
	.content,
	.identity {
		line-height: 1.45;
	}
	.dates {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.archived :global(.bx--inline-notification) {
		max-width: none;
	}
</style>
