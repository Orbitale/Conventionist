<script lang="ts">
	/** Ajout manuel d'une inscription (FS INS-08) ; dépasser la jauge demande un accord explicite. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { addRegistrationManually } from '#lib/api/generated/endpoints/registration/registration.ts';
	import { conflictCode, submitting } from '#lib/events/errors.ts';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let { sessionId, onadded }: { sessionId: string; onadded: () => Promise<void> } = $props();

	const EMPTY = { name: '', partySize: 1 as number | null, contact: '' };
	const form = createForm({
		initial: EMPTY,
		validate: ({ name, partySize }) => ({
			name: name.trim() === '' ? $_('registrations.add.nameRequired') : undefined,
			partySize:
				partySize === null || !Number.isInteger(partySize) || partySize < 1
					? $_('registrations.add.sizeRequired')
					: undefined
		}),
		submit: (values) =>
			submitting(async () => {
				const send = (overrideCapacity: boolean) =>
					api(
						addRegistrationManually(sessionId, {
							name: values.name.trim(),
							partySize: values.partySize ?? 1,
							contact: values.contact.trim() || null,
							overrideCapacity
						})
					);
				try {
					return await send(false);
				} catch (error) {
					if (conflictCode(error) !== 'session_full') throw error;
					const agreed = await confirm({
						title: $_('registrations.add.fullTitle'),
						message: $_('registrations.add.fullText'),
						confirmLabel: $_('registrations.add.fullConfirm')
					});
					if (!agreed) throw error;
					return send(true);
				}
			}),
		onSuccess: async (registration) => {
			notifySuccess($_('registrations.add.done', { values: { name: registration.name } }));
			form.reset(EMPTY);
			await onadded();
		}
	});
</script>

<Form
	{form}
	label={$_('registrations.add.title')}
	submitLabel={$_('registrations.add.submit')}
	guard={false}
>
	<TextField
		{form}
		name="name"
		label={$_('registrations.add.name')}
		maxlength={LIMITS.name}
		required
	/>
	<TextField
		{form}
		name="partySize"
		type="number"
		label={$_('registrations.add.partySize')}
		required
	/>
	<TextField
		{form}
		name="contact"
		label={$_('registrations.add.contact')}
		help={$_('registrations.add.contactHelp')}
		maxlength={LIMITS.email}
	/>
</Form>
