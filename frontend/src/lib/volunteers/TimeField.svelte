<script lang="ts" generics="T extends FormValues">
	/** Heure `HH:MM` du fuseau de l'évènement, reliée à un formulaire (champ natif). */
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';
	import Field from '#lib/ui/form/Field.svelte';

	let { form, name, label }: { form: FormController<T>; name: keyof T & string; label: string } =
		$props();
</script>

<Field {form} {name} {label}>
	{#snippet control({ id, describedBy, invalid })}
		<input
			{id}
			type="time"
			class={['bx--text-input', { 'bx--text-input--invalid': invalid }]}
			required
			aria-describedby={describedBy}
			aria-invalid={invalid}
			bind:value={
				() => String(form.values[name] ?? ''),
				(value) => ((form.values as FormValues)[name] = value)
			}
		/>
	{/snippet}
</Field>

<style>
	input {
		color-scheme: inherit;
	}
</style>
