<script lang="ts">
	/**
	 * Poste bénévole (FS BENO-01) : équipe, lieu (un emplacement du plan OU un texte libre comme
	 * « Buvette »), public ou interne, ce que lisent les bénévoles.
	 */
	import { RadioButton, RadioButtonGroup } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		createVolunteerPost,
		updateVolunteerPost
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import type { VolunteerLocationOptionJsonld } from '#lib/api/generated/model/index.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { volunteerErrors } from './errors.ts';
	import { postValues, type PostPlace } from './post-values.ts';
	import type { Post, Team } from './types.ts';

	let {
		post = undefined,
		teams,
		locations,
		teamId = '',
		onsaved,
		onreload = undefined
	}: {
		post?: Post;
		teams: readonly Team[];
		/** Emplacements actifs du lieu. */
		locations: readonly VolunteerLocationOptionJsonld[];
		teamId?: string;
		onsaved: (post: Post) => void | Promise<void>;
		onreload?: () => void | Promise<void>;
	} = $props();

	const uid = $props.id();
	const workspace = useEvent();

	// svelte-ignore state_referenced_locally (valeurs de départ du formulaire)
	const form = createForm({
		initial: postValues(post, teamId || (workspace.manager ? '' : (teams[0]?.id ?? ''))),
		validate: (values) => ({
			name: values.name.trim() ? undefined : $_('volunteers.violation.name_blank'),
			locationId:
				values.place === 'location' && !values.locationId
					? $_('volunteers.violation.location_unknown')
					: undefined,
			freeLocation:
				values.place === 'free' && !values.freeLocation.trim()
					? $_('volunteers.violation.free_location')
					: undefined
		}),
		submit: (values) =>
			volunteerErrors.submitting(async () => {
				const input = {
					name: values.name.trim(),
					teamId: values.teamId || null,
					locationId: values.place === 'location' ? values.locationId : null,
					freeLocation: values.place === 'free' ? values.freeLocation.trim() : null,
					public: values.public,
					publicDescription: values.publicDescription.trim() || null,
					desiredSkills: values.desiredSkills.trim() || null,
					instructions: values.instructions.trim() || null
				};
				return post
					? await api(updateVolunteerPost(post.id, { ...input, version: post.version }))
					: await api(createVolunteerPost(workspace.id, input));
			}),
		onSuccess: (saved) => {
			form.reset($state.snapshot(form.values));
			return onsaved(saved);
		}
	});

	/** L'emplacement déjà choisi reste proposé, même désactivé depuis. */
	const places = $derived.by(() => {
		const options = locations.map(({ id, fullName }) => ({ value: id, label: fullName }));
		if (post?.locationId && !options.some(({ value }) => value === post.locationId)) {
			options.unshift({ value: post.locationId, label: post.locationFullName ?? post.locationId });
		}
		return options;
	});
	const kinds = $derived<PostPlace[]>(
		places.length > 0 ? ['none', 'location', 'free'] : ['none', 'free']
	);
</script>

<Form
	{form}
	label={post ? $_('volunteers.posts.edit') : $_('volunteers.posts.new')}
	submitLabel={post ? $_('ui.form.save') : $_('volunteers.posts.create')}
	{...onreload ? { onreload } : {}}
>
	<TextField
		{form}
		name="name"
		label={$_('volunteers.posts.name')}
		help={$_('volunteers.posts.nameHelp')}
		maxlength={LIMITS.name}
		required
	/>
	<SelectField
		{form}
		name="teamId"
		label={$_('volunteers.posts.team')}
		options={[
			...(workspace.manager ? [{ value: '', label: $_('volunteers.teams.noTeam') }] : []),
			...teams.map((team) => ({ value: team.id, label: team.name }))
		]}
	/>
	<RadioButtonGroup
		legendText={$_('volunteers.posts.place')}
		name="{uid}-place"
		orientation="vertical"
		bind:selected={() => form.values.place, (value) => (form.values.place = value as PostPlace)}
	>
		{#each kinds as kind (kind)}
			<RadioButton value={kind} labelText={$_(`volunteers.posts.placeKind.${kind}`)} />
		{/each}
	</RadioButtonGroup>
	{#if form.values.place === 'location'}
		<SelectField
			{form}
			name="locationId"
			label={$_('volunteers.posts.location')}
			options={[{ value: '', label: $_('volunteers.posts.chooseLocation') }, ...places]}
			required
		/>
	{:else if form.values.place === 'free'}
		<TextField
			{form}
			name="freeLocation"
			label={$_('volunteers.posts.freeLocation')}
			help={$_('volunteers.posts.freeLocationHelp')}
			maxlength={LIMITS.name}
			required
		/>
	{/if}
	<CheckboxField
		{form}
		name="public"
		label={$_('volunteers.posts.public')}
		help={$_('volunteers.posts.publicHelp')}
	/>
	{#if form.values.public}
		<TextField
			{form}
			name="publicDescription"
			label={$_('volunteers.posts.publicDescription')}
			multiline
			rows={3}
			maxlength={LIMITS.text}
		/>
		<TextField
			{form}
			name="desiredSkills"
			label={$_('volunteers.posts.skills')}
			multiline
			rows={2}
			maxlength={LIMITS.text}
		/>
	{/if}
	<TextField
		{form}
		name="instructions"
		label={$_('volunteers.posts.instructions')}
		help={$_('volunteers.posts.instructionsHelp')}
		multiline
		rows={3}
		maxlength={LIMITS.text}
	/>
</Form>
