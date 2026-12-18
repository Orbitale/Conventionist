<script
	lang="ts"
	generics="T extends FormValues & { minVolunteers: number | null; maxVolunteers: number | null; selfService: boolean }"
>
	/** Besoin d'un créneau : minimum, maximum (vide = pas de plafond, BENO-R3), libre-service. */
	import { _ } from 'svelte-i18n';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';

	let { form }: { form: FormController<T> } = $props();
</script>

<div class="need">
	<TextField
		{form}
		name="minVolunteers"
		type="number"
		label={$_('volunteers.shift.min')}
		help={$_('volunteers.shift.minHelp')}
		required
	/>
	<TextField
		{form}
		name="maxVolunteers"
		type="number"
		label={$_('volunteers.shift.max')}
		help={$_('volunteers.shift.maxHelp')}
	/>
</div>
<CheckboxField
	{form}
	name="selfService"
	label={$_('volunteers.shift.selfService')}
	help={$_('volunteers.shift.selfServiceHelp')}
/>

<style>
	.need {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
		gap: 1.5rem;
	}
</style>
