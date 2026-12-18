<script lang="ts">
	/** Annuler une séance (FS PROG-09) : conséquences annoncées, message aux inscrits, sort du créneau. */
	import { Checkbox, TextArea } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		cancelSession,
		getSessionChangeImpact
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type { SessionForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import ActionModal from '#lib/events/ActionModal.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	let {
		session,
		onclose,
		oncancelled
	}: {
		session: SessionForManagerJsonld;
		onclose: () => void;
		oncancelled: (session: SessionForManagerJsonld) => void;
	} = $props();

	const uid = $props.id();
	let reason = $state('');
	let deleteSlot = $state(false);
	const impact = createQuery(() => api(getSessionChangeImpact(session.id)));
</script>

<ActionModal
	heading={$_('schedule.cancel.title', { values: { title: session.title } })}
	submitLabel={$_('schedule.cancel.submit')}
	danger
	submit={async () => {
		oncancelled(
			await api(
				cancelSession(session.id, {
					version: session.version,
					reason: reason.trim() || null,
					deleteSlot
				})
			)
		);
	}}
	{onclose}
	focus="#{uid}-reason"
	testid="cancel-session-modal"
>
	<QueryView query={impact}>
		{#snippet children(data)}
			<p>
				{$_('schedule.cancel.impact', {
					values: {
						registrations: data.registrationCount,
						seats: data.attendeeCount,
						shifts: data.linkedShifts.length
					}
				})}
			</p>
		{/snippet}
	</QueryView>
	<div class="fields">
		<TextArea
			id="{uid}-reason"
			labelText={$_('schedule.cancel.reason')}
			helperText={$_('schedule.cancel.reasonHelp')}
			rows={3}
			maxCount={LIMITS.text}
			bind:value={reason}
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
