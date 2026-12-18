import { get } from 'svelte/store';
import { api_call } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { errorMessage } from '#lib/errors.ts';
import { pluralTranslator, t } from '#lib/i18n/index.ts';
import { toast } from '#lib/toast.svelte.ts';
import type { ScheduledActivity } from '#lib/types.ts';

export type ScheduleDecision = 'accept' | 'reject';

/**
 * Accept / reject a scheduled activity after confirmation (ADM-013, ADM-014, ADM-019): BR-013 and
 * BR-014 conflicts come back as `conflict` errors and are flashed. Accepting lists the competing
 * proposals that will be rejected, before (confirmation) and after (toast) (Q-24). Rejecting is
 * destructive (rejected is final): Cancel has the focus (Q-20). Resolves to the updated scheduled
 * activity, or `null` when cancelled or failed.
 */
export async function decideSchedule(
	scheduledActivityId: string,
	decision: ScheduleDecision
): Promise<ScheduledActivity | null> {
	const translate = get(t);
	const translatePlural = pluralTranslator(translate);
	let competing: ScheduledActivity[] = [];
	if (decision === 'accept') {
		try {
			// BR-013: exactly the proposals that accepting turns `rejected` (Q-24).
			const preview = await api_call<ScheduledActivity[]>('preview_accept_scheduled_activity', {
				scheduledActivityId
			});
			competing = Array.isArray(preview) ? preview : [];
		} catch {
			// The accept command reports the real problem (not found, forbidden...).
			competing = [];
		}
	}
	const message =
		competing.length > 0
			? translatePlural('schedule.list.confirm_accept_rejecting', competing.length)
			: translate(`schedule.list.confirm_${decision}`);
	const confirmed = await confirm(message, {
		variant: decision === 'accept' && competing.length === 0 ? 'primary' : 'danger',
		confirmLabel: translate(`schedule.list.confirm_${decision}_short`),
		details: competing.map((other) =>
			other.submitted_by_username
				? translate('schedule.proposal_by', {
						name: other.activity_name,
						username: other.submitted_by_username
					})
				: other.activity_name
		)
	});
	if (!confirmed) {
		return null;
	}
	try {
		const updated = await api_call<ScheduledActivity>(`${decision}_scheduled_activity`, {
			scheduledActivityId
		});
		toast(
			competing.length > 0
				? translatePlural('schedule.accepted_rejecting', competing.length, {
						name: updated.activity_name
					})
				: translate(`schedule.${decision}ed`, { name: updated.activity_name })
		);
		return updated;
	} catch (error) {
		toast(errorMessage(error, translate), 'danger');
		return null;
	}
}
