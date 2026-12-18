<script lang="ts" generics="T extends FormValues">
	/**
	 * Champ de texte relié à un formulaire : libellé visible, aide, erreur reliée au champ
	 * (`aria-describedby`, posé par Carbon) et annoncée (FS A11Y-04).
	 */
	import { PasswordInput, TextArea, TextInput } from 'carbon-components-svelte';
	import type { HTMLInputAttributes } from 'svelte/elements';
	import { _ } from 'svelte-i18n';
	import type { FormController, FormValues } from './form.svelte.ts';

	let {
		form,
		name,
		label,
		help = '',
		type = 'text',
		multiline = false,
		rows = 4,
		required = false,
		disabled = false,
		maxlength = undefined,
		autocomplete = undefined,
		placeholder = ''
	}: {
		form: FormController<T>;
		name: keyof T & string;
		label: string;
		help?: string;
		type?: 'text' | 'email' | 'url' | 'tel' | 'password' | 'number';
		multiline?: boolean;
		rows?: number;
		required?: boolean;
		disabled?: boolean;
		maxlength?: number;
		autocomplete?: HTMLInputAttributes['autocomplete'];
		placeholder?: string;
	} = $props();

	const uid = $props.id();
	const id = $derived(`${uid}-${name}`);
	const error = $derived(form.errorFor(name));
	// Carbon relie l'erreur par `aria-errormessage` ; on ajoute `aria-describedby`, mieux restitué.
	const describedBy = $derived(error !== undefined ? `error-${id}` : undefined);
	const labelText = $derived(required ? label : `${label} ${$_('ui.form.optional')}`);

	$effect(() => form.registerField(name, { label, id }));

	const read = () => {
		const value = form.values[name];
		return value === null || value === undefined ? '' : String(value);
	};
	const write = (value: string | number | null | undefined) => {
		const text = value === null || value === undefined ? '' : String(value);
		(form.values as FormValues)[name] =
			type === 'number' ? (text === '' ? null : Number(text)) : text;
	};
</script>

{#if multiline}
	<TextArea
		{id}
		{name}
		{rows}
		{labelText}
		helperText={help}
		{placeholder}
		{disabled}
		{required}
		maxCount={maxlength}
		invalid={error !== undefined}
		invalidText={error ?? ''}
		aria-describedby={describedBy}
		bind:value={read, write}
	/>
{:else if type === 'password'}
	<PasswordInput
		{id}
		{name}
		{labelText}
		helperText={help}
		{placeholder}
		{disabled}
		{required}
		autocomplete={autocomplete ?? 'current-password'}
		hidePasswordLabel={$_('ui.form.hidePassword')}
		showPasswordLabel={$_('ui.form.showPassword')}
		invalid={error !== undefined}
		invalidText={error ?? ''}
		aria-describedby={describedBy}
		bind:value={read, write}
	/>
{:else}
	<TextInput
		{id}
		{name}
		{type}
		{labelText}
		helperText={help}
		{placeholder}
		{disabled}
		{required}
		{maxlength}
		{autocomplete}
		invalid={error !== undefined}
		invalidText={error ?? ''}
		aria-describedby={describedBy}
		bind:value={read, write}
	/>
{/if}
