<script lang="ts">
	/**
	 * Accueil de l'organisation : d'abord ce qui attend une action, puis les évènements en cours et à
	 * venir, les équipes bénévoles et les lieux. Chaque rubrique dépend des droits du compte ; un
	 * compte qui n'a encore rien voit par quoi commencer.
	 */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listMyEvents } from '#lib/api/generated/endpoints/event/event.ts';
	import { listMyVenues } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type {
		EventSummaryForManagerJsonld,
		VenueForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import EventCards from '#lib/events/EventCards.svelte';
	import { homeTodos, isCurrent } from '#lib/manage/home.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import VenueCards from '#lib/venues/VenueCards.svelte';
	import { fetchMyTeams } from '#lib/volunteers/api.ts';
	import TeamCards from '#lib/volunteers/TeamCards.svelte';

	const canCreateVenue = $derived(session.can('venues.create'));
	const canCreateEvent = $derived(session.can('events.create'));

	const query = createQuery(async () => {
		const [events, venues, teams] = await Promise.all([
			session.can('events')
				? fetchAll<EventSummaryForManagerJsonld>((page) => api(listMyEvents(page)))
				: [],
			session.can('venues')
				? fetchAll<VenueForManagerJsonld>((page) => api(listMyVenues(page)))
				: [],
			session.account?.leadsTeam ? fetchMyTeams() : []
		]);
		return { events, venues, teams };
	});
</script>

<Page title={$_('manage.home.title')} subtitle={$_('manage.home.subtitle')}>
	<QueryView {query}>
		{#snippet children({ events, venues, teams })}
			{const todos = $derived(homeTodos(events, teams))}
			{const current = $derived(events.filter(isCurrent))}
			{const started = $derived(events.length + venues.length + teams.length > 0)}

			{#if started}
				<section aria-labelledby="home-todo" data-testid="home-todo">
					<h2 id="home-todo">{$_('manage.home.todo')}</h2>
					{#each todos as todo (todo.id)}
						<div class="todo" data-testid="home-todo-item">
							<h3>
								{todo.title}{#if todo.context}<span class="muted"> · {todo.context}</span>{/if}
							</h3>
							<ul>
								{#each todo.actions as action (action.label)}
									<li>
										<AppLink to={action.to}>
											{$_(action.label, { values: { count: action.count } })}
											<span class="bx--visually-hidden"> — {todo.title}</span>
										</AppLink>
									</li>
								{/each}
							</ul>
						</div>
					{:else}
						<p class="muted">{$_('manage.home.nothing')}</p>
					{/each}
				</section>
			{:else}
				<section aria-labelledby="home-start" data-testid="home-start">
					<h2 id="home-start">{$_('manage.home.start')}</h2>
					{#if canCreateVenue && canCreateEvent}
						<ol class="steps">
							<li>
								<h3>{$_('manage.home.venueStep')}</h3>
								<p>{$_('manage.home.venueStepText')}</p>
								<LinkButton to="/manage/venues/new" testid="home-create-venue">
									{$_('venues.list.create')}
								</LinkButton>
							</li>
							<li>
								<h3>{$_('manage.home.eventStep')}</h3>
								<p>{$_('manage.home.eventStepText')}</p>
								<LinkButton to="/manage/events/new" kind="tertiary" testid="home-create-event">
									{$_('events.list.create')}
								</LinkButton>
							</li>
						</ol>
					{:else}
						<p>{$_('manage.home.empty')}</p>
					{/if}
				</section>
			{/if}

			{#if current.length > 0 || (started && canCreateEvent)}
				<section aria-labelledby="home-events" data-testid="home-events">
					<div class="head">
						<h2 id="home-events">{$_('manage.home.events')}</h2>
						{#if events.length > 0}
							<AppLink to="/manage/events">{$_('manage.home.allEvents')}</AppLink>
						{/if}
					</div>
					{#if current.length > 0}
						<EventCards events={current} />
					{:else}
						<p class="muted">{$_('manage.home.noEvent')}</p>
						<LinkButton to="/manage/events/new" testid="home-create-event">
							{$_('events.list.create')}
						</LinkButton>
					{/if}
				</section>
			{/if}

			{#if teams.length > 0}
				<section aria-labelledby="home-teams" data-testid="home-teams">
					<h2 id="home-teams">{$_('manage.home.teams')}</h2>
					<TeamCards {teams} />
				</section>
			{/if}

			{#if venues.length > 0}
				<section aria-labelledby="home-venues" data-testid="home-venues">
					<div class="head">
						<h2 id="home-venues">{$_('manage.home.venues')}</h2>
						<AppLink to="/manage/venues">{$_('manage.home.allVenues')}</AppLink>
					</div>
					<VenueCards {venues} />
				</section>
			{/if}

			{#if session.can('instance')}
				<section aria-labelledby="home-instance" data-testid="home-instance">
					<h2 id="home-instance">{$_('manage.home.instance')}</h2>
					<p class="muted">{$_('manage.home.instanceText')}</p>
					<LinkButton to="/manage/instance" kind="tertiary">
						{$_('manage.home.instanceOpen')}
					</LinkButton>
				</section>
			{/if}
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
	h3 {
		font-size: 1rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	.head {
		display: flex;
		flex-wrap: wrap;
		gap: 0 1.5rem;
		align-items: baseline;
	}
	.head :global(a) {
		display: inline-block;
		min-height: 1.5rem;
	}
	.muted {
		color: var(--cds-text-secondary, #525252);
		font-weight: 400;
	}
	p.muted {
		margin-bottom: 1rem;
	}
	.todo {
		max-width: 44rem;
		margin-bottom: 1rem;
		padding: 0.75rem 1rem;
		border-inline-start: 4px solid var(--cds-support-warning, #f1c21b);
		background: var(--cds-layer-01, #f4f4f4);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.todo :global(a) {
		display: flex;
		align-items: center;
		min-height: 2.75rem;
		font-size: 1rem;
	}
	.steps {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr));
		gap: 1rem;
		max-width: 60rem;
		margin: 0;
		padding: 0;
		list-style: none;
		counter-reset: step;
	}
	.steps li {
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
		counter-increment: step;
	}
	.steps h3::before {
		content: counter(step) '. ';
	}
	.steps p {
		margin-block: 0.5rem 1rem;
	}
</style>
