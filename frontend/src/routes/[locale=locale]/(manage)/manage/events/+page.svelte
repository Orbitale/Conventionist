<script lang="ts">
	/** Mes évènements (FS EVT-01) : à venir, brouillons, passés, archivés ; supervision pour un SA. */
	import { Toggle } from 'carbon-components-svelte';
	import Add from 'carbon-icons-svelte/lib/Add.svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { listMyEvents } from '#lib/api/generated/endpoints/event/event.ts';
	import type { EventSummaryForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import EventCards from '#lib/events/EventCards.svelte';
	import { navigate, setParams } from '#lib/events/navigate.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchMyTeams } from '#lib/volunteers/api.ts';
	import TeamCards from '#lib/volunteers/TeamCards.svelte';

	const supervisor = $derived(session.can('instance'));
	const canCreate = $derived(session.can('events.create'));
	const all = $derived(supervisor && page.url.searchParams.get('all') === '1');

	const events = createQuery(() => {
		const everything = all;
		return fetchAll<EventSummaryForManagerJsonld>((range) =>
			api(listMyEvents({ ...range, ...(everything ? { all: true } : {}) }))
		);
	});
	/** Un responsable d'équipe retrouve ici les évènements de ses équipes. */
	const teams = createQuery(async () => (session.account?.leadsTeam ? fetchMyTeams() : []));
	const led = $derived(teams.data ?? []);

	/** Répartition dans l'ordre d'intérêt ; les passés et les archivés, du plus récent au plus ancien. */
	function sections(list: EventSummaryForManagerJsonld[]) {
		const published = list.filter((event) => event.status === 'published');
		return [
			{ key: 'upcoming', events: published.filter((event) => !event.finished) },
			{ key: 'draft', events: list.filter((event) => event.status === 'draft') },
			{ key: 'past', events: published.filter((event) => event.finished).reverse() },
			{ key: 'archived', events: list.filter((event) => event.status === 'archived').reverse() }
		].filter((section) => section.events.length > 0);
	}
</script>

{#snippet create(testid: string)}
	<ActionButton icon={Add} onclick={() => void navigate('/manage/events/new')} {testid}>
		{$_('events.list.create')}
	</ActionButton>
{/snippet}
{#snippet createFirst()}{@render create('event-create-first')}{/snippet}

<Page title={$_('events.list.title')} breadcrumb={[{ label: $_('events.list.title') }]}>
	{#snippet actions()}
		{#if canCreate}{@render create('event-create')}{/if}
	{/snippet}

	{#if supervisor}
		<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
		<Toggle
			size="sm"
			labelText={$_('events.list.all')}
			labelA={$_('events.list.allOff')}
			labelB={$_('events.list.allOn')}
			toggled={all}
			on:toggle={({ detail }) => {
				if (detail.toggled !== all) void setParams({ all: detail.toggled ? '1' : undefined });
			}}
		/>
	{/if}

	{#if led.length > 0}
		<section aria-labelledby="events-teams" data-testid="events-teams">
			<h2 id="events-teams">{$_('manage.home.teams')}</h2>
			<TeamCards teams={led} />
		</section>
	{/if}

	<QueryView
		query={events}
		isEmpty={(list) => list.length === 0 && led.length === 0 && !teams.loading}
		emptyTitle={$_('events.list.emptyTitle')}
		emptyText={canCreate ? $_('events.list.emptyCreate') : $_('events.list.emptyText')}
		emptyActions={canCreate ? createFirst : undefined}
	>
		{#snippet children(list)}
			{#each sections(list) as section (section.key)}
				<section aria-labelledby="events-{section.key}" data-testid="events-{section.key}">
					<h2 id="events-{section.key}">{$_(`events.list.${section.key}`)}</h2>
					<EventCards events={section.events} />
				</section>
			{/each}
		{/snippet}
	</QueryView>
</Page>

<style>
	section {
		margin-block: 1.5rem 2.5rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
</style>
