import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api_call } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { toasts } from '#lib/toast.svelte.ts';
import type { ScheduledActivity } from '#lib/types.ts';
import { decideSchedule } from './schedules.ts';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('#lib/confirm.svelte.ts', () => ({ confirm: vi.fn() }));

function schedule(id: string, name: string, overrides: Partial<ScheduledActivity> = {}) {
	return {
		id,
		activity_name: name,
		time_slot_id: 'ts1',
		submitted_by_username: 'visitor',
		can_change_state: true,
		...overrides
	} as ScheduledActivity;
}

const TARGET = schedule('sa1', 'Visitor activity');

describe('decideSchedule (ADM-013/014, BR-013, Q-24)', () => {
	beforeEach(() => {
		toasts.splice(0);
		vi.mocked(api_call).mockReset();
		vi.mocked(confirm).mockReset();
	});

	it('lists the proposals that accepting rejects, then reports them', async () => {
		vi.mocked(api_call).mockImplementation(async (command) => {
			return command === 'preview_accept_scheduled_activity'
				? [schedule('sa2', 'Jeu A'), schedule('sa3', 'Jeu B', { submitted_by_username: null })]
				: { ...TARGET, state: 'accepted' };
		});
		vi.mocked(confirm).mockResolvedValue(true);

		expect(await decideSchedule('sa1', 'accept')).toMatchObject({ state: 'accepted' });
		expect(api_call).toHaveBeenCalledWith('preview_accept_scheduled_activity', {
			scheduledActivityId: 'sa1'
		});
		expect(confirm).toHaveBeenCalledWith(
			'Accepter ce programme ? Les 2 autres propositions de ce créneau seront refusées (définitivement) :',
			{ variant: 'danger', confirmLabel: 'Accepter', details: ['Jeu A (par visitor)', 'Jeu B'] }
		);
		expect(toasts.map((toast) => toast.message)).toEqual([
			'« Visitor activity » a été acceptée ; les 2 autres propositions du créneau ont été refusées.'
		]);
	});

	it('asks a plain confirmation without competing proposals', async () => {
		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'preview_accept_scheduled_activity' ? [] : TARGET
		);
		vi.mocked(confirm).mockResolvedValue(false);
		expect(await decideSchedule('sa1', 'accept')).toBeNull();
		expect(confirm).toHaveBeenCalledWith('Accepter ce programme?', {
			variant: 'primary',
			confirmLabel: 'Accepter',
			details: []
		});
		expect(api_call).not.toHaveBeenCalledWith('accept_scheduled_activity', expect.anything());
	});

	it('rejects as a destructive action, without looking for competitors', async () => {
		vi.mocked(api_call).mockResolvedValue({ ...TARGET, state: 'rejected' });
		vi.mocked(confirm).mockResolvedValue(true);
		await decideSchedule('sa1', 'reject');
		expect(confirm).toHaveBeenCalledWith('Rejeter ce programme?', {
			variant: 'danger',
			confirmLabel: 'Rejeter',
			details: []
		});
		expect(api_call).toHaveBeenCalledTimes(1);
	});
});
