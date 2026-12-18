<script lang="ts">
	/** Choix du jour : boutons côte à côte jusqu'à sept jours, liste déroulante au-delà. */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { dayLabel } from './days.ts';

	let {
		days,
		value,
		onchange,
		label = undefined,
		allLabel = undefined
	}: {
		days: string[];
		value: string;
		onchange: (day: string) => void;
		label?: string;
		/** Ajoute un premier choix « tous les jours », de valeur `''`. */
		allLabel?: string;
	} = $props();

	const uid = $props.id();
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const name = $derived(label ?? $_('schedule.day'));
</script>

{#if days.length <= 7}
	<div class="days" role="group" aria-label={name} data-testid="day-picker">
		{#if allLabel}
			<button type="button" aria-pressed={value === ''} onclick={() => onchange('')}>
				{allLabel}
			</button>
		{/if}
		{#each days as day (day)}
			<button type="button" aria-pressed={day === value} onclick={() => onchange(day)}>
				{dayLabel(day, lang, 'short')}
			</button>
		{/each}
	</div>
{:else}
	<div data-testid="day-picker">
		<Select
			id="{uid}-day"
			labelText={name}
			bind:selected={() => value, (next) => onchange(String(next))}
		>
			{#if allLabel}<SelectItem value="" text={allLabel} />{/if}
			{#each days as day (day)}<SelectItem value={day} text={dayLabel(day, lang)} />{/each}
		</Select>
	</div>
{/if}

<style>
	.days {
		display: flex;
		flex-wrap: wrap;
	}
	button {
		min-height: 2.5rem;
		margin: 0 -1px -1px 0;
		padding: 0 1rem;
		border: 1px solid var(--cds-border-strong, #8d8d8d);
		background: none;
		color: var(--cds-text-primary, #161616);
		font: inherit;
		font-size: 0.875rem;
		cursor: pointer;
	}
	button:hover {
		background: var(--cds-layer-hover, #e8e8e8);
	}
	button[aria-pressed='true'] {
		background: var(--cds-background-inverse, #393939);
		color: var(--cds-text-inverse, #fff);
	}
	button:focus-visible {
		position: relative;
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 1px;
	}
</style>
