<script lang="ts">
	/** Équipes dont le compte est responsable : évènement, dates et ce qui attend une action. */
	import { _, locale } from 'svelte-i18n';
	import type { MyVolunteerTeamJsonld } from '#lib/api/generated/model/index.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { eventDates } from '#lib/site/format.ts';
	import AppLink from '#lib/ui/AppLink.svelte';

	let { teams }: { teams: readonly MyVolunteerTeamJsonld[] } = $props();
</script>

<ul data-testid="team-cards">
	{#each teams as team (team.id)}
		<li style:--team={team.color}>
			<h3>
				<AppLink to={`/manage/events/${team.eventId}/volunteers`} data-testid="team-card">
					{team.name}
				</AppLink>
			</h3>
			<p>{team.eventName}</p>
			<p class="muted">
				{eventDates(team, team.timezone, $locale ?? DEFAULT_LOCALE)}{#if team.finished}
					· {$_('events.status.finished')}{:else if team.eventStatus === 'draft'}
					· {$_('events.status.draft')}{/if}
			</p>
			{#if team.pendingWishes > 0}
				<p class="todo">{$_('manage.home.wishes', { values: { count: team.pendingWishes } })}</p>
			{/if}
			{#if team.understaffedShifts > 0}
				<p class="todo">
					{$_('events.pending.understaffedShifts', { values: { count: team.understaffedShifts } })}
				</p>
			{/if}
		</li>
	{/each}
</ul>

<style>
	ul {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(100%, 20rem), 1fr));
		gap: 1rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		min-width: 0;
		padding: 1rem;
		border-inline-start: 4px solid var(--team);
		background: var(--cds-layer-01, #f4f4f4);
		overflow-wrap: anywhere;
	}
	h3 {
		font-size: 1.25rem;
		font-weight: 400;
	}
	h3 :global(a) {
		display: inline-block;
		min-height: 1.5rem;
		color: var(--cds-link-primary, #0f62fe);
	}
	.muted {
		color: var(--cds-text-secondary, #525252);
	}
	.todo {
		font-size: 0.875rem;
		font-weight: 600;
	}
</style>
