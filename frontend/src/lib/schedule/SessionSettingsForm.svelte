<script lang="ts">
	/**
	 * Visibilité, accès et capacité d'une séance (FS PROG-06, PROG-07). La masquer
	 * quand elle a des inscrits demande confirmation ; une capacité sous les places prises est refusée.
	 */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { updateSessionSettings } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type { SessionForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { conflictCode, conflictNumber, submitting } from '#lib/events/errors.ts';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		session,
		onsaved,
		onreload
	}: {
		session: SessionForManagerJsonld;
		onsaved: (session: SessionForManagerJsonld) => void;
		onreload: () => Promise<SessionForManagerJsonld | undefined>;
	} = $props();

	const values = (from: SessionForManagerJsonld) => ({
		visible: from.visible,
		access: from.access,
		registrationsOpen: from.registrationsOpen,
		capacity: from.capacity ?? null,
		maxGroupSize: from.maxGroupSize as number | null,
		attendeeMessage: from.attendeeMessage ?? '',
		version: from.version
	});

	const form = createForm({
		// svelte-ignore state_referenced_locally
		initial: values(session),
		validate: ({ capacity }) => ({
			capacity:
				capacity !== null && (!Number.isInteger(capacity) || capacity < 0)
					? $_('schedule.settings.capacityInvalid')
					: undefined
		}),
		submit: (input) =>
			submitting(async () => {
				const send = (accepted: boolean) =>
					api(
						updateSessionSettings(session.id, {
							...input,
							maxGroupSize: input.maxGroupSize ?? 1,
							attendeeMessage: input.attendeeMessage.trim() || null,
							confirm: accepted
						})
					);
				try {
					return await send(false);
				} catch (error) {
					if (conflictCode(error) !== 'confirmation_required') throw error;
					const agreed = await confirm({
						title: $_('schedule.settings.hideTitle'),
						message: $_('schedule.settings.hideText', {
							values: {
								registrations: conflictNumber(error, 'registrationCount'),
								seats: conflictNumber(error, 'attendeeCount')
							}
						}),
						danger: true,
						confirmLabel: $_('schedule.settings.hideConfirm')
					});
					if (!agreed) throw error;
					return send(true);
				}
			}),
		onSuccess: (saved) => {
			form.reset(values(saved));
			onsaved(saved);
			notifySuccess($_('schedule.settings.saved'));
		}
	});

	async function reload() {
		const fresh = await onreload();
		if (fresh) form.reset(values(fresh));
	}
</script>

<Form {form} label={$_('schedule.settings.title')} onreload={reload}>
	<CheckboxField
		{form}
		name="visible"
		label={$_('schedule.settings.visible')}
		help={$_('schedule.settings.visibleHelp')}
	/>
	<SelectField
		{form}
		name="access"
		label={$_('schedule.settings.access')}
		options={[
			{ value: 'free', label: $_('schedule.settings.accessFree') },
			{ value: 'registration', label: $_('schedule.settings.accessRegistration') }
		]}
	/>
	{#if form.values.access === 'registration'}
		<CheckboxField
			{form}
			name="registrationsOpen"
			label={$_('schedule.settings.registrationsOpen')}
			help={$_('schedule.settings.registrationsOpenHelp')}
		/>
		<TextField
			{form}
			name="capacity"
			type="number"
			label={$_('schedule.settings.capacity')}
			help={$_('schedule.settings.capacityHelp', { values: { taken: session.seatsTaken } })}
		/>
		<TextField
			{form}
			name="maxGroupSize"
			type="number"
			label={$_('schedule.settings.maxGroupSize')}
			help={$_('schedule.settings.maxGroupSizeHelp')}
			required
		/>
		<TextField
			{form}
			name="attendeeMessage"
			label={$_('schedule.settings.message')}
			help={$_('schedule.settings.messageHelp')}
			multiline
			rows={3}
			maxlength={LIMITS.text}
		/>
	{/if}
</Form>
