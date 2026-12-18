<script lang="ts">
	/** Jauge d'une séance : le texte porte l'information, la barre l'illustre. */
	import { gaugeText } from '#lib/schedule/slot-text.ts';
	import { fillRate } from './registrations.ts';

	let { session }: { session: { seatsTaken: number; capacity?: number | null } } = $props();
	const rate = $derived(fillRate(session));
</script>

<span class="gauge" data-testid="gauge">
	<span>{gaugeText(session)}</span>
	{#if rate !== undefined}
		<span class={['bar', { full: rate === 100 }]} aria-hidden="true">
			<span style:width="{rate}%"></span>
		</span>
	{/if}
</span>

<style>
	.gauge {
		display: inline-flex;
		flex-direction: column;
		gap: 0.25rem;
		min-width: 9rem;
		font-variant-numeric: tabular-nums;
	}
	.bar {
		height: 0.375rem;
		background: var(--cds-border-subtle, #c6c6c6);
	}
	.bar span {
		display: block;
		height: 100%;
		background: var(--cds-interactive, #0f62fe);
	}
	.bar.full span {
		background: var(--cds-text-primary, #161616);
	}
</style>
