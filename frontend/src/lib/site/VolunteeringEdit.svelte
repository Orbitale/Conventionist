<script lang="ts" module>
	import type { MyVolunteeringUpdateMyVolunteeringInput } from '#lib/api/generated/model/myVolunteeringUpdateMyVolunteeringInput.ts';

	/** Ce que la personne modifie ; l'appelant ajoute le jeton du lien, ou la version lue. */
	export type VolunteeringInput = Omit<MyVolunteeringUpdateMyVolunteeringInput, 'version'>;

	export type EditableVolunteering = {
		name: string;
		ownPhone?: string | null;
		skills?: string | null;
		anywhere: boolean;
		availabilities: readonly { startsAt: string; endsAt: string }[];
		availabilityComment?: string | null;
	};
</script>

<script lang="ts">
	/**
	 * Modifier ses coordonnées et ses disponibilités de bénévole (FS BEN-05), depuis le lien de suivi
	 * comme depuis « Mon espace » : seul l'enregistrement change, par `save`.
	 */
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import PublicForm from './PublicForm.svelte';
	import { draftOf, volunteerDays } from './ranges.ts';
	import RangesField from './RangesField.svelte';
	import type { PublicEvent } from './types.ts';
	import { resolveRanges } from './volunteer-form.ts';

	let {
		volunteer,
		event,
		save,
		onreload = undefined,
		oncancel = undefined
	}: {
		volunteer: EditableVolunteering;
		event: PublicEvent;
		/** Enregistre et prévient la personne ; une erreur levée s'affiche dans le formulaire. */
		save: (input: VolunteeringInput) => Promise<void>;
		/** Relit la fiche après un conflit de version. */
		onreload?: () => Promise<void>;
		oncancel?: () => void;
	} = $props();

	const uid = $props.id();
	const rangesId = `${uid}-availabilities`;
	const days = $derived(volunteerDays(event.days, new Date(), event.timezone));
	// Une plage déjà enregistrée peut être passée : seule la saisie est vérifiée.
	const ANY_TIME = new Date(0);

	const valuesOf = (from: EditableVolunteering) => ({
		name: from.name,
		phone: from.ownPhone ?? '',
		skills: from.skills ?? '',
		anywhere: from.anywhere,
		availabilities: from.availabilities.map(({ startsAt, endsAt }, index) =>
			draftOf({ startsAt, endsAt }, `saved-${index}`, event.timezone)
		),
		availabilityComment: from.availabilityComment ?? ''
	});

	const form = createForm({
		initial: untrack(() => valuesOf(volunteer)),
		validate: (values) => {
			const { problem } = resolveRanges(values.availabilities, event.timezone, ANY_TIME);
			return {
				name: values.name.trim() ? undefined : $_('public.violation.required'),
				availabilities: problem ? $_(`public.range.problem.${problem}`) : undefined
			};
		},
		submit: (values) =>
			save({
				name: values.name.trim(),
				phone: values.phone.trim() || null,
				skills: values.skills.trim() || null,
				anywhere: values.anywhere,
				availabilities: resolveRanges(values.availabilities, event.timezone, ANY_TIME).ranges,
				availabilityComment: values.availabilityComment.trim() || null
			})
	});

	$effect(() =>
		form.registerField('availabilities', {
			label: $_('public.volunteer.availabilities'),
			id: rangesId
		})
	);

	async function reload() {
		await onreload?.();
		form.reset(valuesOf(volunteer));
	}
</script>

{#snippet cancel()}
	<ActionButton kind="secondary" write={false} onclick={oncancel}>
		{$_('ui.confirm.cancel')}
	</ActionButton>
{/snippet}

<PublicForm
	{form}
	submitLabel={$_('ui.form.save')}
	label={$_('public.volunteering.edit')}
	onreload={onreload ? reload : undefined}
	actions={oncancel ? cancel : undefined}
>
	<TextField
		{form}
		name="name"
		label={$_('public.volunteer.name')}
		autocomplete="name"
		maxlength={LIMITS.name}
		required
	/>
	<TextField
		{form}
		name="phone"
		type="tel"
		label={$_('public.volunteer.phone')}
		help={$_('public.volunteer.phoneHelp')}
		autocomplete="tel"
		maxlength={LIMITS.phone}
	/>
	<CheckboxField {form} name="anywhere" label={$_('public.volunteer.anywhere')} />
	<RangesField
		id={rangesId}
		ranges={form.values.availabilities}
		{days}
		timeZone={event.timezone}
		label={$_('public.volunteer.availabilities')}
		itemLabel={(number) => $_('public.volunteer.availability', { values: { number } })}
		addLabel={$_('public.volunteer.addAvailability')}
		error={form.errorFor('availabilities')}
		onchange={(ranges) => (form.values.availabilities = ranges)}
		testid="availability-ranges"
	/>
	<TextField
		{form}
		name="availabilityComment"
		label={$_('public.volunteer.availabilityComment')}
		multiline
		rows={2}
		maxlength={LIMITS.text}
	/>
	<TextField
		{form}
		name="skills"
		label={$_('public.volunteer.skills')}
		multiline
		rows={2}
		maxlength={LIMITS.text}
	/>
</PublicForm>
