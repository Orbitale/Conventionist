import { render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call } from '#lib/api.ts';
import { PUBLIC_EVENT, publicActivity, publicSlot } from '#lib/components/testing/fixtures.ts';
import { locale } from '#lib/i18n/index.ts';
import { session } from '#lib/stores/session.svelte.ts';
import { toasts } from '#lib/toast.svelte.ts';
import RegisterAttendeePage from './RegisterAttendeePage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	// Anonymous visitors only exist on the web target.
	APP_TARGET: 'web',
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

describe('RegisterAttendeePage (PUB-006)', () => {
	beforeEach(() => {
		session.user = null;
		session.loaded = true;
		toasts.splice(0);
		vi.mocked(goto).mockReset();
		vi.mocked(api_call).mockReset();
	});

	afterEach(() => locale.set('fr'));

	it('sends the page locale for the account created for an anonymous e-mail (F-07, OQ-020)', async () => {
		locale.set('en');
		const user = userEvent.setup();
		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'get_public_scheduled_activity'
				? {
						scheduled_activity: publicActivity(),
						time_slot: publicSlot(),
						event: PUBLIC_EVENT,
						already_registered: false
					}
				: { id: 'at1' }
		);
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });

		await user.type(await screen.findByLabelText(/^Email/), 'new@test.localhost');
		await user.type(screen.getByLabelText(/^Name/), 'Team');
		await user.click(screen.getByRole('button', { name: /Submit registration/ }));

		expect(api_call).toHaveBeenCalledWith('register_attendee', {
			scheduledActivityId: 'sa1',
			payload: { email: 'new@test.localhost', name: 'Team', number_of_attendees: 1 },
			locale: 'en'
		});
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/event/tdc-2025'));
	});
});
