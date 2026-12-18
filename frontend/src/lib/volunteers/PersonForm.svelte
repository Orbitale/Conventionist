<script lang="ts">
	/** Coordonnées et notes internes d'une personne. Ses propres notes ne lui sont jamais montrées. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { updateVolunteer } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { volunteerErrors } from './errors.ts';
	import type { Person } from './types.ts';

	let { person, onsaved }: { person: Person; onsaved: () => void | Promise<void> } = $props();

	const own = $derived(!!person.userId && person.userId === session.account?.id);
	// svelte-ignore state_referenced_locally (valeurs de départ du formulaire)
	const form = createForm({
		initial: {
			name: person.name,
			email: person.email ?? '',
			phone: person.phone ?? '',
			skills: person.skills ?? '',
			internalNotes: person.internalNotes ?? ''
		},
		validate: ({ name }) => ({
			name: name.trim() ? undefined : $_('volunteers.violation.name_blank')
		}),
		submit: (values) =>
			volunteerErrors.submitting(
				async () =>
					await api(
						updateVolunteer(person.id, {
							version: person.version,
							name: values.name.trim(),
							email: values.email.trim() || null,
							phone: values.phone.trim() || null,
							skills: values.skills.trim() || null,
							internalNotes: own ? null : values.internalNotes.trim() || null
						})
					)
			),
		onSuccess: async () => {
			form.reset($state.snapshot(form.values));
			notifySuccess($_('volunteers.people.saved'));
			await onsaved();
		}
	});
</script>

<Form
	{form}
	label={$_('volunteers.people.sheet')}
	submitLabel={$_('ui.form.save')}
	onreload={onsaved}
>
	<TextField
		{form}
		name="name"
		label={$_('volunteers.people.name')}
		maxlength={LIMITS.name}
		required
	/>
	<TextField
		{form}
		name="email"
		type="email"
		label={$_('volunteers.people.email')}
		help={person.userId ? $_('volunteers.people.emailManaged') : ''}
		disabled={!!person.userId}
		maxlength={LIMITS.email}
		autocomplete="off"
	/>
	<TextField
		{form}
		name="phone"
		type="tel"
		label={$_('volunteers.people.phone')}
		maxlength={LIMITS.phone}
		autocomplete="off"
	/>
	<TextField
		{form}
		name="skills"
		label={$_('volunteers.people.skills')}
		multiline
		rows={2}
		maxlength={LIMITS.text}
	/>
	{#if !own}
		<TextField
			{form}
			name="internalNotes"
			label={$_('volunteers.people.notes')}
			help={$_('volunteers.people.notesHelp')}
			multiline
			maxlength={LIMITS.text}
		/>
	{/if}
</Form>
