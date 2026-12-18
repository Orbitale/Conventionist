<script lang="ts">
	/**
	 * « Ce qui gêne » : les créneaux nommés par un refus `slot_overlap` / `slots_out_of_range`, ou
	 * trouvés d'avance dans l'interface — activité, emplacement, jour et heures, avec un lien.
	 */
	import { _, locale } from 'svelte-i18n';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import type { LocationLike } from '#lib/venues/tree.ts';
	import { dayLabel, dayOf, timeRange } from './days.ts';
	import type { SlotConflict } from './overlap.ts';
	import { locationName } from './slot-text.ts';

	let {
		slots,
		locations,
		timeZone,
		title,
		known = [],
		hidden = 0,
		scheduleBase = undefined
	}: {
		slots: SlotConflict[];
		locations: readonly LocationLike[];
		timeZone: string;
		title: string;
		/** Créneaux déjà lus : donnent le nom de l'activité en place. */
		known?: ReadonlyArray<{ id: string; session?: { title: string } | null }>;
		/** Nombre de créneaux non listés. */
		hidden?: number;
		/** `/manage/events/{id}/schedule` : rend chaque créneau cliquable. */
		scheduleBase?: string;
	} = $props();

	const titleOf = (id: string) => {
		const slot = known.find((candidate) => candidate.id === id);
		return slot ? (slot.session?.title ?? $_('schedule.slot.empty')) : $_('schedule.slot.slot');
	};
</script>

<div class="conflicts" data-testid="conflict-list">
	<p class="title">{title}</p>
	<ul>
		{#each slots as slot (slot.id)}
			{const day = $derived(dayOf(slot.startsAt, timeZone))}
			<li>
				{#if scheduleBase}
					<AppLink to={`${scheduleBase}/slots/${slot.id}?day=${day}`}>{titleOf(slot.id)}</AppLink>
				{:else}
					<strong>{titleOf(slot.id)}</strong>
				{/if}
				— {locationName(locations, slot.locationId)},
				{dayLabel(day, $locale ?? DEFAULT_LOCALE, 'short')}
				{timeRange(slot, timeZone, $_('schedule.nextDay'))}
			</li>
		{/each}
		{#if hidden > 0}<li>{$_('schedule.conflict.more', { values: { count: hidden } })}</li>{/if}
	</ul>
</div>

<style>
	.conflicts {
		padding: 0.75rem 1rem;
		border-left: 3px solid var(--cds-support-error, #da1e28);
		background: var(--cds-notification-background-error, #fff1f1);
		color: var(--cds-text-primary, #161616);
	}
	.title {
		font-weight: 600;
	}
	ul {
		margin: 0.25rem 0 0 1.25rem;
		list-style: disc;
	}
	li {
		overflow-wrap: anywhere;
	}
</style>
