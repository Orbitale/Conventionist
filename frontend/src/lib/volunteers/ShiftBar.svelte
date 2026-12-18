<script lang="ts">
	/** Créneau dans la frise : lien vers sa page, effectif et personnes affectées. */
	import { _ } from 'svelte-i18n';
	import WarningAltFilled from 'carbon-icons-svelte/lib/WarningAltFilled.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { timeRange } from '#lib/schedule/days.ts';
	import { coverageOf, missingOf } from './staffing.ts';
	import type { Shift } from './types.ts';

	let {
		shift,
		people,
		to,
		timeZone
	}: { shift: Shift; people: string[]; to: string; timeZone: string } = $props();

	const coverage = $derived(coverageOf(shift));
	const missing = $derived(missingOf(shift));
</script>

<AppLink {to} class="shift-bar {coverage}" data-testid="shift-bar" data-shift={shift.id}>
	<span class="top">
		{#if missing > 0}<WarningAltFilled size={16} aria-hidden="true" />{/if}
		<strong>{shift.filled}/{shift.minVolunteers}</strong>
		<span class="time">{timeRange(shift, timeZone)}</span>
	</span>
	<span class="names">
		{people.length > 0 ? people.join(', ') : $_('volunteers.planning.nobody')}
	</span>
	{#if missing > 0}
		<span class="bx--visually-hidden">
			{$_('volunteers.staffing.missing', { values: { count: missing } })}
		</span>
	{/if}
</AppLink>

<style>
	:global(.shift-bar) {
		display: flex;
		flex-direction: column;
		justify-content: center;
		height: 100%;
		padding: 0.125rem 0.375rem;
		overflow: hidden;
		border-left: 3px solid var(--cds-support-success, #24a148);
		background: var(--cds-layer-accent-01, #e0e0e0);
		color: var(--cds-text-primary, #161616);
		font-size: 0.75rem;
		line-height: 1.3;
		text-decoration: none;
	}
	:global(.shift-bar:hover) {
		background: var(--cds-layer-accent-hover-01, #d1d1d1);
	}
	:global(.shift-bar:focus-visible) {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	:global(.shift-bar.understaffed) {
		border: 1px solid var(--cds-support-error, #da1e28);
		border-left-width: 3px;
		background: var(--cds-background, #fff);
	}
	.top {
		display: flex;
		gap: 0.25rem;
		align-items: center;
		font-variant-numeric: tabular-nums;
		white-space: nowrap;
	}
	.top :global(svg) {
		flex: none;
		fill: var(--cds-support-error, #da1e28);
	}
	.names {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	@container (max-width: 7.5rem) {
		.time {
			display: none;
		}
	}
</style>
