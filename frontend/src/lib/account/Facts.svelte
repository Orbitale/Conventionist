<script lang="ts">
	/** Précisions « libellé : valeur » ; une valeur vide n'est pas affichée. */
	let { items }: { items: { label: string; value: string | null | undefined; testid?: string }[] } =
		$props();
	const shown = $derived(items.filter(({ value }) => value));
</script>

<dl>
	{#each shown as { label, value, testid } (label)}
		<div>
			<dt>{label}</dt>
			<dd data-testid={testid}>{value}</dd>
		</div>
	{/each}
</dl>

<style>
	dl {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(14rem, 100%), 1fr));
		gap: 1rem 1.5rem;
		max-width: 52rem;
		margin: 0 0 2rem;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	dd {
		margin: 0;
		font-weight: 600;
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
</style>
