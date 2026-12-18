<script lang="ts">
	import { adminUrls } from '#lib/admin/paths.ts';
	import type { CalendarSelection } from '#lib/admin/calendar.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { formatDateTime, toLocalDateTime } from '#lib/utils/format.ts';
	import Modal from '../Modal.svelte';

	interface Props {
		selection: CalendarSelection | null;
		busy?: boolean;
		onClose: () => void;
		onAccept: (id: string) => void;
		onReject: (id: string) => void;
		onSaveSlot: (selection: Extract<CalendarSelection, { kind: 'new_slot' }>) => void;
		onRemoveSlot: (id: string) => void;
	}

	let {
		selection,
		busy = false,
		onClose,
		onAccept,
		onReject,
		onSaveSlot,
		onRemoveSlot
	}: Props = $props();

	// Port of templates/admin/calendar/event/modal.html.twig (ADM-016..ADM-019), Svelte-driven.
	// Dates in the shared format (Q-36).
	const format = (date: Date) => formatDateTime(toLocalDateTime(date), $locale);
</script>

{#if selection}
	<Modal labelledby="calendar-modal-title" {onClose}>
		<div class="modal-header">
			<h2 class="modal-title fs-5" id="calendar-modal-title">
				{selection.kind === 'activity' ? $t('labels.activity') : $t('labels.time_slot')}
			</h2>
			<button type="button" class="btn-close" aria-label={$t('common.close')} onclick={onClose}
			></button>
		</div>
		<div class="modal-body">
			{#if selection.kind === 'activity'}
				<h3 class="h4">{selection.title}</h3>
			{:else if selection.kind === 'new_slot'}
				<p class="text-warning-emphasis">⚠ {$t('calendar.modal.unconfigured_timeslot')}</p>
			{/if}
			<p>
				{$t('event.startsAt.colon')}
				{format(selection.start)}
				<br />
				{$t('event.endsAt.colon')}
				{format(selection.end)}
			</p>
			{#if selection.kind === 'activity'}
				<!-- Q-28: every activity can be opened, whatever its state. -->
				<div class="d-flex flex-wrap gap-2">
					{#if selection.canBeValidated}
						<button
							type="button"
							class="btn btn-success"
							disabled={busy}
							onclick={() => onAccept(selection.id)}
						>
							<i class="fas fa-check" aria-hidden="true"></i>
							{$t('schedule.list.confirm_accept_short')}
						</button>
						<button
							type="button"
							class="btn btn-danger"
							disabled={busy}
							onclick={() => onReject(selection.id)}
						>
							<i class="fas fa-xmark" aria-hidden="true"></i>
							{$t('schedule.list.confirm_reject_short')}
						</button>
					{/if}
					<a
						class="btn btn-outline-secondary ms-auto"
						href={$adminUrls.view('scheduled-activities', selection.id)}
					>
						<i class="fas fa-eye" aria-hidden="true"></i>
						{$t('common.view')}
					</a>
				</div>
			{/if}
		</div>
		{#if selection.kind !== 'activity'}
			<div class="modal-footer d-block">
				{#if selection.kind === 'empty_slot'}
					<p>{$t('calendar.modal.empty_slot_add')}</p>
					<a
						class="btn btn-primary"
						href={$adminUrls.create('scheduled-activities', { slot_id: selection.id })}
					>
						<i class="fas fa-plus" aria-hidden="true"></i>
						{$t('calendar.modal.add_schedule_to_timeslot')}
					</a>
				{:else}
					<div class="d-flex gap-2">
						<button
							type="button"
							class="btn btn-success"
							disabled={busy}
							onclick={() => onSaveSlot(selection)}
						>
							<i class="fas fa-check" aria-hidden="true"></i>
							{$t('common.save')}
						</button>
						<button
							type="button"
							class="btn btn-danger"
							disabled={busy}
							onclick={() => onRemoveSlot(selection.id)}
						>
							<i class="fas fa-trash" aria-hidden="true"></i>
							{$t('labels.remove')}
						</button>
					</div>
				{/if}
			</div>
		{/if}
	</Modal>
{/if}
