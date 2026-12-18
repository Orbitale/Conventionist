<script lang="ts">
	/** Ajout manuel d'une personne déjà d'accord : acceptée d'emblée (FS BENO-06). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { addVolunteerManually } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { volunteerErrors } from '#lib/volunteers/errors.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
	const form = createForm({
		initial: { name: '', email: '', phone: '', skills: '' },
		validate: ({ name }) => ({
			name: name.trim() ? undefined : $_('volunteers.violation.name_blank')
		}),
		submit: (values) =>
			volunteerErrors.submitting(
				async () =>
					await api(
						addVolunteerManually(workspace.id, {
							name: values.name.trim(),
							email: values.email.trim() || null,
							phone: values.phone.trim() || null,
							skills: values.skills.trim() || null
						})
					)
			),
		onSuccess: async (person) => {
			notifySuccess($_('volunteers.people.added', { values: { name: person.name } }));
			await navigate(`/manage/events/${workspace.id}/volunteers/people/${person.id}`);
		}
	});
</script>

<VolunteersPage
	title={$_('volunteers.people.add')}
	crumbs={[{ label: $_('volunteers.nav.people'), to: '/volunteers/people' }]}
	managerOnly
>
	<p class="intro">{$_('volunteers.people.addHelp')}</p>
	<ReadOnly>
		<Form {form} submitLabel={$_('volunteers.people.addSubmit')}>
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
				help={$_('volunteers.people.emailHelp')}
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
		</Form>
	</ReadOnly>
</VolunteersPage>

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 1.5rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
