<script lang="ts">
	/** Retenir ou refuser une proposition, avec un message facultatif pour l'animateur (PROP-07). */
	import { TextArea } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import ActionModal from '#lib/events/ActionModal.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		heading,
		text,
		submitLabel,
		danger = false,
		submit,
		onclose
	}: {
		heading: string;
		text: string;
		submitLabel: string;
		danger?: boolean;
		submit: (message: string | null) => Promise<void>;
		onclose: () => void;
	} = $props();

	const uid = $props.id();
	let message = $state('');
</script>

<ActionModal
	{heading}
	{submitLabel}
	{danger}
	submit={() => submit(message.trim() || null)}
	{onclose}
	focus="#{uid}-message"
	testid="decision-modal"
>
	<p class="text">{text}</p>
	<TextArea
		id="{uid}-message"
		labelText={$_('proposals.decision.message')}
		helperText={$_('proposals.decision.messageHelp')}
		rows={4}
		maxCount={LIMITS.text}
		bind:value={message}
	/>
</ActionModal>

<style>
	.text {
		margin-bottom: 1rem;
	}
</style>
