<script lang="ts">
	/** Ouvertures : propositions, inscriptions, bénévolat, et règles d'inscription (FS EVT-05). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { updateEventSettings } from '#lib/api/generated/endpoints/event/event.ts';
	import type { EventForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { submitting } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import DateTimeField from '#lib/ui/time/DateTimeField.svelte';

	const workspace = useEvent();
	const zone = $derived(workspace.event.timezone);
	const uid = $props.id();

	const values = (event: EventForManagerJsonld) => ({
		proposalsOpen: event.proposalsOpen,
		proposalsDeadline: event.proposalsDeadline ?? '',
		registrationsOpen: event.registrationsOpen,
		registrationsOpenAt: event.registrationsOpenAt ?? '',
		volunteerApplicationsOpen: event.volunteerApplicationsOpen,
		volunteerApplicationsDeadline: event.volunteerApplicationsDeadline ?? '',
		hostsManageRegistrations: event.hostsManageRegistrations,
		accountRequiredForRegistration: event.accountRequiredForRegistration,
		maxConcurrentSeats: event.maxConcurrentSeats ?? null,
		version: event.version
	});

	const form = createForm({
		initial: values(workspace.event),
		submit: (input) =>
			submitting(() =>
				api(
					updateEventSettings(workspace.id, {
						...input,
						proposalsDeadline: input.proposalsDeadline || null,
						registrationsOpenAt: input.registrationsOpenAt || null,
						volunteerApplicationsDeadline: input.volunteerApplicationsDeadline || null
					})
				)
			),
		onSuccess: (event) => {
			workspace.set(event);
			form.reset(values(event));
			notifySuccess($_('events.openings.saved'));
		}
	});

	async function reload() {
		await workspace.reload();
		form.reset(values(workspace.event));
	}
	const DATES = [
		'proposalsDeadline',
		'registrationsOpenAt',
		'volunteerApplicationsDeadline'
	] as const;
	$effect(() => {
		const undo = DATES.map((name) =>
			form.registerField(name, { label: $_(`events.openings.${name}`), id: `${uid}-${name}` })
		);
		return () => undo.forEach((run) => run());
	});
</script>

{#snippet date(name: (typeof DATES)[number])}
	<DateTimeField
		id="{uid}-{name}"
		{name}
		label={$_(`events.openings.${name}`)}
		help={$_(`events.openings.${name}Help`)}
		timeZone={zone}
		bind:value={() => form.values[name], (value) => (form.values[name] = value)}
		error={form.errorFor(name)}
	/>
{/snippet}

<EventPage title={$_('events.openings.title')} section="settings">
	<ReadOnly>
		<Form {form} onreload={reload}>
			<fieldset>
				<legend>{$_('events.openings.proposals')}</legend>
				<CheckboxField
					{form}
					name="proposalsOpen"
					label={$_('events.openings.proposalsOpen')}
					help={$_('events.openings.proposalsOpenHelp')}
				/>
				{@render date('proposalsDeadline')}
			</fieldset>
			<fieldset>
				<legend>{$_('events.openings.registrations')}</legend>
				<CheckboxField
					{form}
					name="registrationsOpen"
					label={$_('events.openings.registrationsOpen')}
					help={$_('events.openings.registrationsOpenHelp')}
				/>
				{@render date('registrationsOpenAt')}
				<CheckboxField
					{form}
					name="accountRequiredForRegistration"
					label={$_('events.openings.accountRequired')}
					help={$_('events.openings.accountRequiredHelp')}
				/>
				<CheckboxField
					{form}
					name="hostsManageRegistrations"
					label={$_('events.openings.hostsManage')}
					help={$_('events.openings.hostsManageHelp')}
				/>
				<TextField
					{form}
					name="maxConcurrentSeats"
					type="number"
					label={$_('events.openings.maxSeats')}
					help={$_('events.openings.maxSeatsHelp')}
				/>
			</fieldset>
			<fieldset>
				<legend>{$_('events.openings.volunteers')}</legend>
				<CheckboxField
					{form}
					name="volunteerApplicationsOpen"
					label={$_('events.openings.volunteersOpen')}
					help={$_('events.openings.volunteersOpenHelp')}
				/>
				{@render date('volunteerApplicationsDeadline')}
			</fieldset>
		</Form>
	</ReadOnly>
</EventPage>

<style>
	fieldset {
		display: flex;
		flex-direction: column;
		gap: 1.25rem;
		min-width: 0;
		margin: 0 0 1rem;
		padding: 0;
		border: 0;
	}
	legend {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
</style>
