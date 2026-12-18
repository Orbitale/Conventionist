<script lang="ts">
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { updateOrganizationActivity } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type { OrganizationActivityJsonld } from '#lib/api/generated/model/index.ts';
	import { submitting } from '#lib/events/errors.ts';
	import RichTextField from '#lib/events/RichTextField.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { activityTypeOptions } from './activity-types.ts';

	let {
		activity,
		onclose,
		onsaved
	}: {
		activity: OrganizationActivityJsonld;
		onclose: () => void;
		onsaved: () => Promise<void>;
	} = $props();

	const form = createForm({
		// svelte-ignore state_referenced_locally
		initial: {
			name: activity.name,
			type: activity.type,
			description: activity.description ?? '',
			audience: activity.audience ?? '',
			hostDisplayName: activity.hostDisplayName ?? '',
			version: activity.version
		},
		validate: ({ name }) => ({
			name: name.trim() === '' ? $_('schedule.activity.nameRequired') : undefined
		}),
		submit: (values) =>
			submitting(() =>
				api(
					updateOrganizationActivity(activity.id, {
						name: values.name.trim(),
						type: values.type,
						version: values.version,
						description: values.description || null,
						audience: values.audience.trim() || null,
						hostDisplayName: values.hostDisplayName.trim() || null
					})
				)
			),
		onSuccess: async (saved) => {
			notifySuccess($_('schedule.activity.saved', { values: { name: saved.name } }));
			await onsaved();
		}
	});
</script>

<Form {form} label={activity.name} onreload={onsaved}>
	<TextField
		{form}
		name="name"
		label={$_('schedule.activity.name')}
		maxlength={LIMITS.name}
		required
	/>
	<SelectField
		{form}
		name="type"
		label={$_('schedule.activity.type')}
		options={activityTypeOptions()}
	/>
	<RichTextField {form} name="description" label={$_('schedule.activity.description')} />
	<TextField
		{form}
		name="audience"
		label={$_('schedule.activity.audience')}
		maxlength={LIMITS.line}
	/>
	<TextField
		{form}
		name="hostDisplayName"
		label={$_('schedule.activity.host')}
		help={$_('schedule.activity.hostHelp')}
		maxlength={LIMITS.name}
	/>
	{#snippet actions()}
		<ActionButton kind="secondary" write={false} onclick={onclose}>
			{$_('ui.confirm.cancel')}
		</ActionButton>
	{/snippet}
</Form>
