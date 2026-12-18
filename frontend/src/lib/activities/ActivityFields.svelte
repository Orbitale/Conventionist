<script lang="ts" generics="T extends ActivityValues & FormValues">
	/** Champs d'une activité (FS PROP-02) : l'essentiel d'abord, les précisions ensuite. */
	import { _ } from 'svelte-i18n';
	import RichTextField from '#lib/events/RichTextField.svelte';
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { ACTIVITY_TYPES } from '#lib/site/schedule.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import type { ActivityValues } from './activity.ts';

	let { form }: { form: FormController<T> } = $props();

	const types = $derived([
		{ value: '', label: $_('activities.form.typeChoose') },
		...ACTIVITY_TYPES.map((type) => ({ value: type, label: $_(`site.types.${type}`) }))
	]);
</script>

<TextField
	{form}
	name="name"
	label={$_('activities.form.name')}
	help={$_('activities.form.nameHelp')}
	maxlength={LIMITS.name}
	required
/>
<SelectField {form} name="type" label={$_('activities.form.type')} options={types} required />
<RichTextField
	{form}
	name="description"
	label={$_('activities.form.description')}
	help={$_('activities.form.descriptionHelp')}
/>
<TextField
	{form}
	name="audience"
	label={$_('activities.form.audience')}
	help={$_('activities.form.audienceHelp')}
	maxlength={LIMITS.line}
/>
<div class="numbers">
	<TextField
		{form}
		name="usualDurationMinutes"
		type="number"
		label={$_('activities.form.duration')}
		help={$_('activities.form.durationHelp')}
	/>
	<TextField {form} name="minParticipants" type="number" label={$_('activities.form.min')} />
	<TextField {form} name="maxParticipants" type="number" label={$_('activities.form.max')} />
</div>
<TextField
	{form}
	name="requiredEquipment"
	label={$_('activities.form.equipment')}
	help={$_('activities.form.equipmentHelp')}
	multiline
	rows={2}
	maxlength={LIMITS.text}
/>
<TextField
	{form}
	name="specialNeeds"
	label={$_('activities.form.needs')}
	help={$_('activities.form.needsHelp')}
	multiline
	rows={2}
	maxlength={LIMITS.text}
/>

<style>
	.numbers {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(12rem, 100%), 1fr));
		gap: 1.5rem 1rem;
		align-items: start;
	}
</style>
