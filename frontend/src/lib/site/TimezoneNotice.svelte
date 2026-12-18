<script lang="ts">
	/** Rappelle que les heures sont celles de l'évènement, et si l'appareil en a une autre (RT-01). */
	import { _ } from 'svelte-i18n';
	import { deviceTimeZone, offsetMinutes } from '#lib/ui/time/event-time.ts';
	import { zoneCity } from './format.ts';

	let { timeZone, at }: { timeZone: string; at: string } = $props();

	const device = deviceTimeZone();
	const differs = $derived(
		offsetMinutes(new Date(at), timeZone) !== offsetMinutes(new Date(at), device)
	);
</script>

<p class="zone" data-testid="timezone">
	{$_('site.zone.text', { values: { city: zoneCity(timeZone), timeZone } })}
	{#if differs}
		<strong data-testid="timezone-differs">
			{$_('site.zone.differs', { values: { device: zoneCity(device) } })}
		</strong>
	{/if}
</p>

<style>
	.zone {
		margin: 0 0 1rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	strong {
		color: var(--cds-text-primary, #161616);
	}
</style>
