import { render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call } from '#lib/api.ts';
import { PUBLIC_EVENT, publicSlot } from '#lib/components/testing/fixtures.ts';
import { session } from '#lib/stores/session.svelte.ts';
import { toasts } from '#lib/toast.svelte.ts';
import SubmitActivityPage from './SubmitActivityPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	// Anonymous visitors only exist on the web target.
	APP_TARGET: 'web',
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

describe('SubmitActivityPage (PUB-007)', () => {
	beforeEach(() => {
		session.user = null;
		session.loaded = true;
		toasts.splice(0);
		vi.mocked(goto).mockReset();
		vi.mocked(api_call).mockReset();
	});

	it('submits a new activity with the e-mail of an anonymous visitor', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'get_public_time_slot'
				? { time_slot: publicSlot(), event: PUBLIC_EVENT, my_activities: [] }
				: { id: 'sa9' }
		);
		render(SubmitActivityPage, { timeSlotId: 'ts1' });

		await user.type(await screen.findByLabelText(/Adresse e-mail/), 'new@test.localhost');
		await user.type(screen.getByRole('textbox', { name: /^Nom/ }), 'Murder party');
		await user.type(screen.getByLabelText(/Nombre maximum de participants/), '8');
		await user.click(screen.getByRole('button', { name: /Envoyer/ }));

		expect(api_call).toHaveBeenCalledWith('submit_activity_to_slot', {
			timeSlotId: 'ts1',
			payload: {
				email: 'new@test.localhost',
				new_activity: { name: 'Murder party', description: '', max_number_of_participants: 8 }
			},
			// F-07: the account created for this e-mail gets the page locale (OQ-020).
			locale: 'fr'
		});
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/evenement/tdc-2025'));
		expect(toasts[0]).toMatchObject({ level: 'success' });
	});

	it('refuses closed slots (BR-017)', async () => {
		vi.mocked(api_call).mockResolvedValue({
			time_slot: publicSlot({ can_submit_activity: false }),
			event: PUBLIC_EVENT,
			my_activities: []
		});
		render(SubmitActivityPage, { timeSlotId: 'ts1' });
		await waitFor(() =>
			expect(goto).toHaveBeenCalledWith('/evenement/tdc-2025', { replace: true })
		);
		expect(toasts[0]).toMatchObject({
			level: 'danger',
			message: "Ce créneau n'est pas ouvert aux inscriptions."
		});
	});
});
