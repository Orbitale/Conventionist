<script lang="ts" generics="V extends string">
	/** Choix exclusif parmi quelques valeurs : boutons à bascule nommés, repliés si la place manque. */
	let {
		label,
		options,
		value,
		onchange,
		testid = undefined
	}: {
		label: string;
		/** `label` déjà traduit. */
		options: ReadonlyArray<{ value: V; label: string }>;
		value: V;
		onchange: (value: V) => void;
		testid?: string;
	} = $props();
</script>

<div role="group" aria-label={label} data-testid={testid}>
	{#each options as option (option.value)}
		<button
			type="button"
			aria-pressed={option.value === value}
			data-value={option.value}
			onclick={() => onchange(option.value)}
		>
			{option.label}
		</button>
	{/each}
</div>

<style>
	div {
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
