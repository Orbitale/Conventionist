import { render, screen } from '@testing-library/svelte';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api_call } from '#lib/api.ts';
import { LOCAL_USER } from '#lib/backend/context.ts';
import { PUBLIC_EVENT, publicActivity, publicSlot } from '#lib/components/testing/fixtures.ts';
import { session } from '#lib/stores/session.svelte.ts';
import RegisterAttendeePage from './RegisterAttendeePage.svelte';
import SubmitActivityPage from './SubmitActivityPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	APP_TARGET: 'demo',
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

describe('public forms in the local targets (Q-33)', () => {
	beforeEach(() => {
		session.user = LOCAL_USER;
		session.loaded = true;
		vi.mocked(api_call).mockReset();
	});

	it('does not show the e-mail of the built-in administrator when proposing an activity', async () => {
		vi.mocked(api_call).mockResolvedValue({
			time_slot: publicSlot(),
			event: PUBLIC_EVENT,
			my_activities: []
		});
		render(SubmitActivityPage, { timeSlotId: 'ts1' });
		expect(await screen.findByRole('button', { name: /Envoyer/ })).toBeInTheDocument();
		expect(screen.queryByLabelText(/Adresse e-mail/)).not.toBeInTheDocument();
		expect(screen.queryByDisplayValue(/local-admin/)).not.toBeInTheDocument();
	});

	it('does not prefill the attendee name with "local-admin"', async () => {
		vi.mocked(api_call).mockResolvedValue({
			scheduled_activity: publicActivity(),
			time_slot: publicSlot(),
			event: PUBLIC_EVENT,
			already_registered: false
		});
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });
		expect(await screen.findByRole('textbox', { name: /^Nom/ })).toHaveValue('');
		expect(screen.queryByDisplayValue(/local-admin/)).not.toBeInTheDocument();
	});
});
