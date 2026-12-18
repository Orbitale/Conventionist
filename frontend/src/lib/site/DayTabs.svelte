<script lang="ts">
	/**
	 * Onglets de jours (patron ARIA « tabs », FS PUB-03) : flèches, Début et Fin changent de jour.
	 * Le panneau est fourni par la page avec `id={panelId}` et `aria-labelledby`.
	 */
	import { _, locale } from 'svelte-i18n';
	import { shortDayLabel } from './format.ts';

	let {
		days,
		selected,
		today,
		panelId,
		onselect
	}: {
		days: readonly string[];
		selected: string;
		/** Jour courant dans le fuseau de l'évènement : signalé « aujourd'hui ». */
		today: string;
		panelId: string;
		onselect: (day: string) => void;
	} = $props();

	const buttons: Record<string, HTMLButtonElement | null> = {};

	function onkeydown(event: KeyboardEvent) {
		const index = days.indexOf(selected);
		const last = days.length - 1;
		const target = {
			ArrowRight: index === last ? 0 : index + 1,
			ArrowLeft: index === 0 ? last : index - 1,
			Home: 0,
			End: last
		}[event.key];
		const day = target === undefined ? undefined : days[target];
		if (!day) return;
		event.preventDefault();
		buttons[day]?.focus();
		onselect(day);
	}
</script>

<div class="days" role="tablist" aria-label={$_('site.schedule.days')} data-testid="day-tabs">
	{#each days as day (day)}
		<button
			bind:this={buttons[day]}
			type="button"
			role="tab"
			id={`${panelId}-${day}`}
			aria-selected={day === selected}
			aria-controls={panelId}
			tabindex={day === selected ? 0 : -1}
			onclick={() => onselect(day)}
			{onkeydown}
		>
			{shortDayLabel(day, $locale ?? 'fr')}
			{#if day === today}<span class="today">{$_('site.schedule.today')}</span>{/if}
		</button>
	{/each}
</div>

<style>
	.days {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
		margin-bottom: 1rem;
	}
	button {
		min-height: 3rem;
		padding: 0.5rem 1rem;
		border: 1px solid var(--cds-border-strong, #8d8d8d);
		background: transparent;
		color: var(--cds-text-primary, #161616);
		font: inherit;
		line-height: 1.25;
		cursor: pointer;
	}
	button:hover {
		background: var(--cds-layer-hover, #e5e5e5);
	}
	button[aria-selected='true'] {
		border-color: var(--cds-text-primary, #161616);
		background: var(--cds-text-primary, #161616);
		color: var(--cds-background, #ffffff);
		font-weight: 600;
	}
	button:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 2px;
	}
	.today {
		display: block;
		margin-top: 0.125rem;
		font-size: 0.75rem;
		line-height: 1.25;
	}
</style>
