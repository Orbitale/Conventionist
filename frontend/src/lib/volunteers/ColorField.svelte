<script lang="ts" generics="T extends FormValues & { color: string }">
	/** Couleur `#rrggbb` d'une équipe ou d'une liste de badges : sélecteur natif et code lisible. */
	import Field from '#lib/ui/form/Field.svelte';
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';

	let {
		form,
		label,
		help = ''
	}: { form: FormController<T>; label: string; help?: string } = $props();
</script>

<Field {form} name="color" {label} {help}>
	{#snippet control({ id, describedBy, invalid })}
		<span class="color">
			<input
				{id}
				type="color"
				aria-describedby={describedBy}
				aria-invalid={invalid}
				bind:value={() => form.values.color, (value) => (form.values.color = value)}
			/>
			<span>{form.values.color}</span>
		</span>
	{/snippet}
</Field>

<style>
	.color {
		display: flex;
		gap: 0.75rem;
		align-items: center;
		font-family: 'IBM Plex Mono', monospace;
	}
	input {
		width: 4rem;
		height: 2.5rem;
		padding: 0.25rem;
		border: 1px solid var(--cds-border-strong, #8d8d8d);
		background: var(--cds-field-01, #f4f4f4);
		cursor: pointer;
	}
	input:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 1px;
	}
</style>
