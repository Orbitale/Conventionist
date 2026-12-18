<script lang="ts" generics="T extends FormValues">
	/** Case à cocher reliée à un formulaire ; l'aide et l'erreur sont reliées par `aria-describedby`. */
	import { Checkbox } from 'carbon-components-svelte';
	import type { FormController, FormValues } from './form.svelte.ts';

	let {
		form,
		name,
		label,
		help = '',
		disabled = false
	}: {
		form: FormController<T>;
		name: keyof T & string;
		label: string;
		help?: string;
		disabled?: boolean;
	} = $props();

	const uid = $props.id();
	const id = $derived(`${uid}-${name}`);
	const error = $derived(form.errorFor(name));
	const describedBy = $derived(
		[help ? `${id}-help` : '', error ? `${id}-error` : ''].filter(Boolean).join(' ') || undefined
	);

	$effect(() => form.registerField(name, { label, id }));
</script>

<div class="checkbox-field">
	<Checkbox
		{id}
		{name}
		labelText={label}
		{disabled}
		aria-describedby={describedBy}
		aria-invalid={error ? 'true' : undefined}
		bind:checked={
			() => form.values[name] === true,
			(value) => ((form.values as FormValues)[name] = value === true)
		}
	/>
	{#if help}<p class="bx--form__helper-text" id={`${id}-help`}>{help}</p>{/if}
	{#if error}<p class="bx--form-requirement error" id={`${id}-error`}>{error}</p>{/if}
</div>

<style>
	.error {
		display: block;
		max-height: none;
		color: var(--cds-text-error, #da1e28);
	}
</style>
