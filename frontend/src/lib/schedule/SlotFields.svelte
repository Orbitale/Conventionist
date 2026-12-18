<script lang="ts">
	/** Champs d'un créneau (création et modification) et avertissement de chevauchement anticipé. */
	import { _ } from 'svelte-i18n';
	import type {
		LocationNodeJsonld,
		TimeSlotForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import PeriodFields from '#lib/events/PeriodFields.svelte';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import type { FormController } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { locationOptions } from './columns.ts';
	import ConflictList from './ConflictList.svelte';
	import { findConflicts, type SlotConflict } from './overlap.ts';
	import type { SlotValues } from './slots.ts';

	let {
		form,
		locations,
		timeZone,
		known,
		slotId = undefined,
		refused = undefined,
		scheduleBase
	}: {
		form: FormController<SlotValues>;
		locations: LocationNodeJsonld[];
		timeZone: string;
		/** Créneaux déjà connus du jour : préviennent d'un chevauchement avant l'envoi. */
		known: TimeSlotForManagerJsonld[];
		slotId?: string;
		/** Créneaux nommés par le dernier refus du serveur ; priment sur le calcul local. */
		refused?: SlotConflict[] | undefined;
		scheduleBase: string;
	} = $props();

	const conflicts = $derived(refused ?? findConflicts(form.values, known, locations, slotId));
</script>

<SelectField
	{form}
	name="locationId"
	label={$_('schedule.form.location')}
	required
	options={[
		{ value: '', label: $_('schedule.form.chooseLocation') },
		...locationOptions(locations, form.values.locationId)
	]}
/>
<PeriodFields {form} {timeZone} />
{#if conflicts.length > 0}
	<ConflictList
		slots={conflicts}
		{locations}
		{timeZone}
		{known}
		title={$_(refused ? 'schedule.conflict.refused' : 'schedule.conflict.expected')}
		{scheduleBase}
	/>
{/if}
<CheckboxField
	{form}
	name="exclusive"
	label={$_('schedule.form.exclusive')}
	help={$_('schedule.form.exclusiveHelp')}
/>
<CheckboxField
	{form}
	name="proposable"
	label={$_('schedule.form.proposable')}
	help={$_('schedule.form.proposableHelp')}
/>
<TextField
	{form}
	name="equipment"
	label={$_('schedule.form.equipment')}
	help={$_('schedule.form.equipmentHelp')}
	multiline
	rows={2}
	maxlength={LIMITS.text}
/>
