<script lang="ts">
	/** Équipe bénévole : nom, couleur, description (FS BENO-01). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		createVolunteerTeam,
		updateVolunteerTeam
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import ColorField from './ColorField.svelte';
	import { volunteerErrors } from './errors.ts';
	import type { Team } from './types.ts';

	let {
		team = undefined,
		onsaved,
		onreload = undefined
	}: {
		team?: Team;
		onsaved: (team: Team) => void | Promise<void>;
		onreload?: () => void | Promise<void>;
	} = $props();

	const workspace = useEvent();
	// svelte-ignore state_referenced_locally (valeurs de départ du formulaire)
	const form = createForm({
		initial: {
			name: team?.name ?? '',
			color: team?.color ?? '#0f62fe',
			description: team?.description ?? ''
		},
		validate: ({ name }) => ({
			name: name.trim() ? undefined : $_('volunteers.violation.name_blank')
		}),
		submit: (values) =>
			volunteerErrors.submitting(async () => {
				const input = {
					name: values.name.trim(),
					color: values.color,
					description: values.description.trim() || null
				};
				return team
					? await api(updateVolunteerTeam(team.id, { ...input, version: team.version }))
					: await api(createVolunteerTeam(workspace.id, input));
			}),
		onSuccess: (saved) => {
			form.reset($state.snapshot(form.values));
			return onsaved(saved);
		}
	});
</script>

<Form
	{form}
	label={team ? $_('volunteers.teams.edit') : $_('volunteers.teams.new')}
	submitLabel={team ? $_('ui.form.save') : $_('volunteers.teams.create')}
	{...onreload ? { onreload } : {}}
>
	<TextField
		{form}
		name="name"
		label={$_('volunteers.teams.name')}
		maxlength={LIMITS.name}
		required
	/>
	<ColorField {form} label={$_('volunteers.teams.color')} />
	<TextField
		{form}
		name="description"
		label={$_('volunteers.teams.description')}
		multiline
		rows={3}
		maxlength={LIMITS.text}
	/>
</Form>
