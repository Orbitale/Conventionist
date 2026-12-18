<script lang="ts">
	/**
	 * Accepter ou refuser une candidature, ou la remettre en attente, avec un message facultatif. Si la personne a
	 * des affectations, l'API les nomme et demande de confirmer : elles seront retirées.
	 */
	import { TextArea } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		acceptVolunteer,
		declineVolunteer,
		resetVolunteer
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { conflictCode } from './errors.ts';
	import FormModal from './FormModal.svelte';
	import type { Person } from './types.ts';

	let {
		person,
		decision,
		onclose,
		ondone
	}: {
		person: Person;
		decision: 'accept' | 'decline' | 'reset';
		onclose: () => void;
		ondone: () => void | Promise<void>;
	} = $props();

	let message = $state('');
	const values = $derived({ name: person.name });
</script>

<FormModal
	heading={$_(`volunteers.people.${decision}Title`, { values })}
	submitLabel={$_(`volunteers.people.${decision}`)}
	danger={decision === 'decline'}
	submit={async (confirm) => {
		const input = { version: person.version, message: message.trim() || null };
		if (decision === 'accept') {
			await api(acceptVolunteer(person.id, input));
		} else {
			const send = decision === 'decline' ? declineVolunteer : resetVolunteer;
			await api(send(person.id, { ...input, confirm }));
		}
		notifySuccess($_(`volunteers.people.${decision}Done`, { values }));
		await ondone();
	}}
	retry={(error) =>
		conflictCode(error) === 'confirmation_required'
			? $_('volunteers.people.confirmRemoval')
			: undefined}
	{onclose}
	focus="textarea"
	testid="decision-modal"
>
	<TextArea
		labelText={$_('volunteers.people.message')}
		helperText={$_(
			decision === 'accept' ? 'volunteers.people.acceptHelp' : 'volunteers.people.messageHelp'
		)}
		maxlength={LIMITS.text}
		bind:value={message}
	/>
</FormModal>
