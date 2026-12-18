<script lang="ts" module>
	import type { Suggestions } from './suggestions.ts';

	export type RequestValues = {
		desiredSessionCount: number | null;
		suggestions: Suggestions;
		message: string;
	};
</script>

<script lang="ts" generics="T extends RequestValues & FormValues">
	/** Nombre de séances, suggestions et message : commun à l'envoi et à la modification. */
	import { _ } from 'svelte-i18n';
	import type { ProposableSlot, PublicEvent } from '#lib/account/types.ts';
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import type { LocationOption } from './offer.ts';
	import SuggestionsField from './SuggestionsField.svelte';

	let {
		form,
		event,
		slots,
		locations,
		slotsHint = undefined
	}: {
		form: FormController<T>;
		event: PublicEvent;
		slots: readonly ProposableSlot[];
		locations: readonly LocationOption[];
		slotsHint?: string;
	} = $props();

	const uid = $props.id();
	const suggestionsId = `${uid}-suggestions`;
	$effect(() =>
		form.registerField('suggestions', {
			label: $_('activities.suggestions.title'),
			id: suggestionsId
		})
	);
</script>

<TextField
	{form}
	name="desiredSessionCount"
	type="number"
	label={$_('activities.propose.count')}
	help={$_('activities.propose.countHelp')}
	required
/>
<SuggestionsField
	id={suggestionsId}
	value={form.values.suggestions}
	{slots}
	{locations}
	days={event.days}
	timeZone={event.timezone}
	{slotsHint}
	error={form.errorFor('suggestions')}
	onchange={(next) => (form.values.suggestions = next)}
/>
<TextField
	{form}
	name="message"
	label={$_('activities.propose.message')}
	help={$_('activities.propose.messageHelp')}
	multiline
	rows={3}
	maxlength={LIMITS.text}
/>
