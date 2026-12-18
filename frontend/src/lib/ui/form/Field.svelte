<script lang="ts" generics="T extends FormValues">
	/**
	 * Enveloppe d'un contrôle SUR MESURE (sélecteur d'emplacement, éditeur de texte mis en forme…) :
	 * libellé visible, aide et erreur avec les identifiants à relier. Le contrôle reçoit `id`,
	 * `describedBy` et `invalid` et doit les poser sur son élément focalisable.
	 *
	 *     <Field {form} name="location" label="Emplacement">
	 *       {#snippet control({ id, describedBy, invalid })}
	 *         <LocationPicker {id} aria-describedby={describedBy} aria-invalid={invalid} … />
	 *       {/snippet}
	 *     </Field>
	 */
	import type { Snippet } from 'svelte';
	import type { FormController, FormValues } from './form.svelte.ts';

	let {
		form,
		name,
		label,
		help = '',
		control
	}: {
		form: FormController<T>;
		name: keyof T & string;
		label: string;
		help?: string;
		control: Snippet<[{ id: string; describedBy: string | undefined; invalid: boolean }]>;
	} = $props();

	const uid = $props.id();
	const id = $derived(`${uid}-${name}`);
	const error = $derived(form.errorFor(name));
	const describedBy = $derived(
		[help ? `${id}-help` : '', error ? `${id}-error` : ''].filter(Boolean).join(' ') || undefined
	);

	$effect(() => form.registerField(name, { label, id }));
</script>

<div class="bx--form-item">
	<label class="bx--label" for={id}>{label}</label>
	{@render control({ id, describedBy, invalid: error !== undefined })}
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
