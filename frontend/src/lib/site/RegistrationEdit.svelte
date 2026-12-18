<script lang="ts" module>
	import type { MyRegistrationUpdateMyRegistrationInput } from '#lib/api/generated/model/myRegistrationUpdateMyRegistrationInput.ts';

	/** Ce que la personne modifie ; l'appelant ajoute le jeton du lien, ou la version lue. */
	export type RegistrationInput = Omit<MyRegistrationUpdateMyRegistrationInput, 'version'>;
</script>

<script lang="ts">
	/**
	 * Modifier le nom ou l'effectif d'une inscription (FS INS-05, INS-07), depuis le lien de gestion
	 * comme depuis « Mon espace » : seul l'enregistrement change, par `save`.
	 */
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import PartyFields, { companionNames } from './PartyFields.svelte';
	import PublicForm from './PublicForm.svelte';

	let {
		registration,
		seatsLeft = undefined,
		save,
		onreload = undefined
	}: {
		registration: {
			name: string;
			partySize: number;
			companions: readonly string[];
			maxGroupSize: number;
		};
		seatsLeft?: number | null;
		/** Enregistre et prévient la personne ; une erreur levée s'affiche dans le formulaire. */
		save: (input: RegistrationInput) => Promise<void>;
		/** Relit l'inscription après un conflit de version. */
		onreload?: () => Promise<void>;
	} = $props();

	// Une inscription plus grande que la limite actuelle peut être gardée ou réduite.
	const max = $derived(Math.max(registration.maxGroupSize, registration.partySize));

	const form = createForm({
		initial: untrack(() => ({
			name: registration.name,
			partySize: registration.partySize as number | null,
			companions: [...registration.companions]
		})),
		validate: (values) => ({
			name: values.name.trim() ? undefined : $_('public.violation.required'),
			partySize:
				values.partySize !== null &&
				Number.isInteger(values.partySize) &&
				values.partySize >= 1 &&
				values.partySize <= max
					? undefined
					: $_('public.party.sizeInvalid', { values: { max } })
		}),
		submit: (values) =>
			save({
				name: values.name.trim(),
				partySize: values.partySize ?? 1,
				companions: companionNames(values)
			})
	});
</script>

<PublicForm {form} submitLabel={$_('ui.form.save')} label={$_('public.manage.edit')} {onreload}>
	<PartyFields
		{form}
		{max}
		seatsHelp={typeof seatsLeft === 'number'
			? $_('public.manage.moreSeats', { values: { count: seatsLeft } })
			: ''}
	/>
</PublicForm>
