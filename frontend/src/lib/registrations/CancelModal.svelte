<script lang="ts">
	/** Annulation d'une ou de toutes les inscriptions d'une personne, avec motif facultatif. */
	import { TextArea } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import ActionModal from '#lib/events/ActionModal.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		heading,
		text,
		submit,
		onclose
	}: {
		heading: string;
		text: string;
		submit: (reason: string | null) => Promise<void>;
		onclose: () => void;
	} = $props();

	const uid = $props.id();
	let reason = $state('');
</script>

<ActionModal
	{heading}
	submitLabel={$_('registrations.cancel.submit')}
	danger
	submit={() => submit(reason.trim() || null)}
	{onclose}
	focus="#{uid}-reason"
	testid="cancel-registration-modal"
>
	<p class="text">{text}</p>
	<TextArea
		id="{uid}-reason"
		labelText={$_('registrations.cancel.reason')}
		rows={3}
		maxCount={LIMITS.text}
		bind:value={reason}
	/>
</ActionModal>

<style>
	.text {
		margin-bottom: 1rem;
	}
</style>
