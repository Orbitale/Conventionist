<script lang="ts">
	/** Effectif d'un créneau : icône, compte et mot. L'état n'est jamais porté par la seule couleur. */
	import CheckmarkFilled from 'carbon-icons-svelte/lib/CheckmarkFilled.svelte';
	import CheckmarkOutline from 'carbon-icons-svelte/lib/CheckmarkOutline.svelte';
	import WarningAltFilled from 'carbon-icons-svelte/lib/WarningAltFilled.svelte';
	import { _ } from 'svelte-i18n';
	import { coverageOf, missingOf } from './staffing.ts';

	let {
		shift,
		detailed = false
	}: {
		shift: { minVolunteers: number; maxVolunteers?: number | null; filled: number };
		/** Ajoute le besoin en toutes lettres (« besoin : 2 à 4 »). */
		detailed?: boolean;
	} = $props();

	const coverage = $derived(coverageOf(shift));
	const missing = $derived(missingOf(shift));
</script>

<span class="staffing {coverage}" data-testid="staffing" data-coverage={coverage}>
	{#if coverage === 'understaffed'}
		<WarningAltFilled size={16} aria-hidden="true" />
	{:else if coverage === 'full'}
		<CheckmarkFilled size={16} aria-hidden="true" />
	{:else}
		<CheckmarkOutline size={16} aria-hidden="true" />
	{/if}
	<span>
		<strong>
			{$_('volunteers.staffing.count', {
				values: { filled: shift.filled, min: shift.minVolunteers }
			})}
		</strong>
		{coverage === 'understaffed'
			? $_('volunteers.staffing.missing', { values: { count: missing } })
			: $_(`volunteers.staffing.${coverage}`)}
		{#if detailed}
			<span class="need">
				{typeof shift.maxVolunteers === 'number'
					? $_('volunteers.staffing.needRange', {
							values: { min: shift.minVolunteers, max: shift.maxVolunteers }
						})
					: $_('volunteers.staffing.needMin', { values: { min: shift.minVolunteers } })}
			</span>
		{/if}
	</span>
</span>

<style>
	.staffing {
		display: inline-flex;
		gap: 0.375rem;
		align-items: flex-start;
		font-size: 0.875rem;
		line-height: 1.25;
		font-variant-numeric: tabular-nums;
	}
	.staffing :global(svg) {
		flex: none;
		margin-top: 0.0625rem;
		fill: var(--cds-support-success, #24a148);
	}
	.understaffed :global(svg) {
		fill: var(--cds-support-error, #da1e28);
	}
	.need {
		display: block;
		color: var(--cds-text-secondary, #525252);
	}
</style>
