<script lang="ts">
	/** Accepter une annulation demandée par un animateur : la séance est annulée (FS PROP-13). */
	import { Checkbox, TextArea } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { acceptSessionCancellation } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import type { SessionCancellationRequestForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import ActionModal from '#lib/events/ActionModal.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		request,
		onclose,
		onaccepted
	}: {
		request: SessionCancellationRequestForManagerJsonld;
		onclose: () => void;
		onaccepted: () => Promise<void>;
	} = $props();

	const uid = $props.id();
	let message = $state('');
	let deleteSlot = $state(false);
</script>

<ActionModal
	heading={$_('schedule.cancel.title', { values: { title: request.sessionTitle } })}
	submitLabel={$_('schedule.cancel.submit')}
	danger
	submit={async () => {
		await api(
			acceptSessionCancellation(request.id, { deleteSlot, message: message.trim() || null })
		);
		await onaccepted();
	}}
	{onclose}
	focus="#{uid}-message"
	testid="accept-cancellation-modal"
>
	<p>{$_('proposals.requests.acceptText')}</p>
	<div class="fields">
		<TextArea
			id="{uid}-message"
			labelText={$_('schedule.cancel.reason')}
			helperText={$_('schedule.cancel.reasonHelp')}
			rows={3}
			maxCount={LIMITS.text}
			bind:value={message}
		/>
		<Checkbox labelText={$_('schedule.cancel.deleteSlot')} bind:checked={deleteSlot} />
	</div>
</ActionModal>

<style>
	.fields {
		display: flex;
		flex-direction: column;
		gap: 1rem;
		margin-top: 1rem;
	}
</style>
