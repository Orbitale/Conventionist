<script lang="ts">
	import { api_call, ApiError } from '#lib/api.ts';
	import Modal from '#lib/components/Modal.svelte';
	import { confirm } from '#lib/confirm.svelte.ts';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type {
		VolunteerAssignment,
		VolunteerShiftDetail,
		VolunteeringOverview
	} from '#lib/types.ts';
	import { formatDateTimeRange, formatTime } from '#lib/utils/format.ts';
	import { assignmentCandidates, FILL_COLORS, shiftFillText } from '#lib/volunteering/planning.ts';

	interface Props {
		overview: VolunteeringOverview;
		shift: VolunteerShiftDetail;
		/** The user manages the shift's team (`managed_team_ids`): assignment and attendance. */
		canEdit: boolean;
		onClose: () => void;
		/** Something changed: the page reloads the overview. */
		onChanged: () => void;
	}

	let { overview, shift, canEdit, onClose, onChanged }: Props = $props();

	// V-09 assignment, V-11 removal, V-12 attendance of one shift (docs/VOLUNTEERS.md C.4).
	let candidates = $derived(assignmentCandidates(overview, shift));
	let selected = $state('');
	let busy = $state(false);
	/** Last refusal of `assign_volunteer`; `forcible` when only the availabilities object (BR-V-09). */
	let refusal: { message: string; forcible: boolean } | null = $state(null);

	function candidateLabel(candidate: (typeof candidates)[number]): string {
		const notes = [
			candidate.preferred ? $t('volunteering.assign.preferred') : '',
			candidate.overlap ? $t('volunteering.assign.overlap') : '',
			candidate.unavailable ? $t('volunteering.assign.unavailable') : ''
		].filter(Boolean);
		return notes.length
			? `${candidate.volunteer.name} (${notes.join(', ')})`
			: candidate.volunteer.name;
	}

	async function assign(force: boolean) {
		if (!selected) {
			return;
		}
		busy = true;
		refusal = null;
		try {
			await api_call('assign_volunteer', { shiftId: shift.id, volunteerId: selected, force });
			toast($t('volunteering.assign.done'));
			selected = '';
			onChanged();
		} catch (error) {
			refusal = {
				message: errorMessage(error, $t),
				forcible:
					!force &&
					error instanceof ApiError &&
					error.code === 'conflict' &&
					error.message === 'errors.volunteer_unavailable'
			};
		} finally {
			busy = false;
		}
	}

	async function run(command: string, assignment: VolunteerAssignment, success: string) {
		busy = true;
		try {
			await api_call(command, { assignmentId: assignment.id });
			toast($t(success, { name: assignment.volunteer_name }));
			onChanged();
		} catch (error) {
			toast(errorMessage(error, $t), 'danger');
		} finally {
			busy = false;
		}
	}

	async function unassign(assignment: VolunteerAssignment) {
		if (
			await confirm($t('volunteering.assign.remove_confirm', { name: assignment.volunteer_name }))
		) {
			await run('unassign_volunteer', assignment, 'volunteering.assign.removed');
		}
	}

	function attendance(assignment: VolunteerAssignment): string {
		if (assignment.no_show) {
			return $t('volunteering.attendance.no_show');
		}
		if (assignment.checked_in_at && assignment.checked_out_at) {
			return $t('volunteering.attendance.done', {
				in: formatTime(assignment.checked_in_at, $locale),
				out: formatTime(assignment.checked_out_at, $locale)
			});
		}
		if (assignment.checked_in_at) {
			return $t('volunteering.attendance.present', {
				in: formatTime(assignment.checked_in_at, $locale)
			});
		}
		return '';
	}
</script>

<Modal labelledby="shift-modal-title" onClose={() => !busy && onClose()} size="modal-lg">
	<div class="modal-header">
		<h2 class="modal-title h5" id="shift-modal-title">
			{shift.post_name}
			<small class="text-body-secondary">· {shift.team_name}</small>
		</h2>
		<button
			type="button"
			class="btn-close"
			aria-label={$t('common.close')}
			disabled={busy}
			onclick={onClose}
		></button>
	</div>
	<div class="modal-body">
		<p class="mb-1">
			<i class="fas fa-clock" aria-hidden="true"></i>
			{formatDateTimeRange(shift.starts_at, shift.ends_at, $locale)}
		</p>
		{#if shift.booth_label}
			<p class="mb-1">
				<i class="fas fa-location-dot" aria-hidden="true"></i>
				{shift.booth_label}
			</p>
		{/if}
		{#if shift.time_slot}
			<p class="mb-1">
				<i class="fas fa-dice-d20" aria-hidden="true"></i>
				{shift.time_slot.activity_name ?? $t('calendar.free_slot')} · {shift.time_slot.booth_label}
			</p>
		{/if}
		<p>
			<span class="badge text-bg-{FILL_COLORS[shift.fill_status]}">
				{$t(`volunteering.fill.${shift.fill_status}`)}
			</span>
			{$t('volunteering.assign.fill', {
				confirmed: shift.confirmed_count,
				min: shift.min_volunteers,
				capacity: shift.capacity
			})}
			({shiftFillText(shift)})
			{#if !shift.is_open}
				<span class="badge text-bg-secondary">{$t('volunteering.closed_shift')}</span>
			{/if}
		</p>

		<h3 class="h6">{$t('volunteering.assign.assigned')}</h3>
		{#if shift.assignments.length === 0}
			<p class="text-body-secondary">{$t('volunteering.assign.nobody')}</p>
		{:else}
			<ul class="list-group mb-3">
				{#each shift.assignments as assignment (assignment.id)}
					<li class="list-group-item d-flex flex-wrap gap-2 align-items-center">
						<span class="me-auto">
							<strong>{assignment.volunteer_name}</strong>
							{#if assignment.status === 'waitlisted'}
								<span class="badge text-bg-warning">
									{$t('volunteering.assignment_status.waitlisted')}
								</span>
							{/if}
							{#if attendance(assignment)}
								<span class="small text-body-secondary d-block">{attendance(assignment)}</span>
							{/if}
						</span>
						{#if canEdit}
							{#if assignment.status === 'confirmed'}
								{#if !assignment.checked_in_at || assignment.checked_out_at}
									<button
										type="button"
										class="btn btn-sm btn-outline-success"
										disabled={busy}
										onclick={() =>
											run('check_in_volunteer', assignment, 'volunteering.attendance.checked_in')}
									>
										<i class="fas fa-right-to-bracket" aria-hidden="true"></i>
										{$t('volunteering.attendance.check_in')}
									</button>
								{/if}
								{#if assignment.checked_in_at && !assignment.checked_out_at}
									<button
										type="button"
										class="btn btn-sm btn-outline-primary"
										disabled={busy}
										onclick={() =>
											run('check_out_volunteer', assignment, 'volunteering.attendance.checked_out')}
									>
										<i class="fas fa-right-from-bracket" aria-hidden="true"></i>
										{$t('volunteering.attendance.check_out')}
									</button>
								{/if}
								{#if !assignment.no_show}
									<button
										type="button"
										class="btn btn-sm btn-outline-warning"
										disabled={busy}
										onclick={() =>
											run(
												'mark_volunteer_no_show',
												assignment,
												'volunteering.attendance.marked_no_show'
											)}
									>
										<i class="fas fa-user-slash" aria-hidden="true"></i>
										{$t('volunteering.attendance.mark_no_show')}
									</button>
								{/if}
								{#if assignment.checked_in_at || assignment.no_show}
									<button
										type="button"
										class="btn btn-sm btn-outline-secondary"
										disabled={busy}
										onclick={() =>
											run(
												'reset_volunteer_attendance',
												assignment,
												'volunteering.attendance.reset_done'
											)}
									>
										<i class="fas fa-rotate-left" aria-hidden="true"></i>
										{$t('volunteering.attendance.reset')}
									</button>
								{/if}
							{/if}
							<button
								type="button"
								class="btn btn-sm btn-outline-danger"
								disabled={busy}
								onclick={() => unassign(assignment)}
							>
								<i class="fas fa-user-minus" aria-hidden="true"></i>
								{$t('volunteering.assign.remove')}
							</button>
						{/if}
					</li>
				{/each}
			</ul>
		{/if}

		{#if canEdit}
			<form
				class="border-top pt-3"
				onsubmit={(event) => {
					event.preventDefault();
					void assign(false);
				}}
			>
				<label class="form-label" for="shift-assign-volunteer">
					{$t('volunteering.assign.title')}
				</label>
				<div class="input-group">
					<select
						id="shift-assign-volunteer"
						class="form-select"
						bind:value={selected}
						onchange={() => (refusal = null)}
						disabled={busy}
					>
						<option value="">{$t('volunteering.assign.choose')}</option>
						{#each candidates as candidate (candidate.volunteer.id)}
							<option value={candidate.volunteer.id}>{candidateLabel(candidate)}</option>
						{/each}
					</select>
					<button type="submit" class="btn btn-primary" disabled={busy || !selected}>
						<i class="fas fa-user-plus" aria-hidden="true"></i>
						{$t('volunteering.assign.submit')}
					</button>
				</div>
				{#if candidates.length === 0}
					<p class="form-text">{$t('volunteering.assign.no_candidate')}</p>
				{/if}
				{#if refusal}
					<div class="alert alert-warning mt-3 mb-0" role="alert">
						<p class="mb-2">{refusal.message}</p>
						{#if refusal.forcible}
							<button
								type="button"
								class="btn btn-sm btn-warning"
								disabled={busy}
								onclick={() => assign(true)}
							>
								{$t('volunteering.assign.force')}
							</button>
						{/if}
					</div>
				{/if}
			</form>
		{/if}
	</div>
	<div class="modal-footer">
		<button type="button" class="btn btn-secondary" disabled={busy} onclick={onClose}>
			{$t('common.close')}
		</button>
	</div>
</Modal>
