<script lang="ts" generics="T extends FormValues">
	/**
	 * Liste déroulante reliée à un formulaire (libellé, aide, erreur reliée). « (facultatif) » est
	 * ajouté quand on peut vraiment ne rien choisir : champ non requis, avec une option vide.
	 */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import type { FormController, FormValues } from './form.svelte.ts';

	let {
		form,
		name,
		label,
		options,
		help = '',
		disabled = false,
		required = false
	}: {
		form: FormController<T>;
		name: keyof T & string;
		label: string;
		/** `label` déjà traduit. */
		options: Array<{ value: string; label: string }>;
		help?: string;
		disabled?: boolean;
		required?: boolean;
	} = $props();

	const uid = $props.id();
	const id = $derived(`${uid}-${name}`);
	const optional = $derived(!required && options.some(({ value }) => value === ''));
	const error = $derived(form.errorFor(name));

	$effect(() => form.registerField(name, { label, id }));
</script>

<Select
	{id}
	{name}
	labelText={optional ? `${label} ${$_('ui.form.optional')}` : label}
	helperText={help}
	{disabled}
	{required}
	invalid={error !== undefined}
	invalidText={error ?? ''}
	bind:selected={
		() => String(form.values[name] ?? ''),
		(value) => ((form.values as FormValues)[name] = value === undefined ? '' : String(value))
	}
>
	{#each options as option (option.value)}
		<SelectItem value={option.value} text={option.label} />
	{/each}
</Select>
