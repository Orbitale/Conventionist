import { render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call, ApiError } from '#lib/api.ts';
import {
	ADMIN,
	PUBLIC_EVENT,
	publicActivity,
	publicSlot
} from '#lib/components/testing/fixtures.ts';
import { session } from '#lib/stores/session.svelte.ts';
import { toasts } from '#lib/toast.svelte.ts';
import type { PublicScheduledActivityPage } from '#lib/types.ts';
import RegisterAttendeePage from './RegisterAttendeePage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	APP_TARGET: 'web',
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

function pageData(
	overrides: Partial<PublicScheduledActivityPage> = {}
): PublicScheduledActivityPage {
	return {
		scheduled_activity: publicActivity(),
		time_slot: publicSlot(),
		event: PUBLIC_EVENT,
		already_registered: false,
		...overrides
	};
}

/** `get_public_scheduled_activity` answers `data`; `register_attendee` runs `register`. */
function backend(
	data: PublicScheduledActivityPage,
	register: () => Promise<unknown> = async () => ({ id: 'at1' })
) {
	vi.mocked(api_call).mockImplementation(async (command) =>
		command === 'get_public_scheduled_activity' ? data : register()
	);
}

const nameField = () => screen.getByRole('textbox', { name: /^Nom/ });

describe('RegisterAttendeePage flows (PUB-006, LEGACY ActivityAttendeeRegisterControllerTest)', () => {
	beforeEach(() => {
		session.user = null;
		session.loaded = true;
		toasts.splice(0);
		vi.mocked(goto).mockReset();
		vi.mocked(api_call).mockReset();
	});

	it('registers an anonymous visitor with their e-mail', async () => {
		const user = userEvent.setup();
		backend(pageData());
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });

		expect(
			await screen.findByRole('heading', { name: 'Inscription à une activité' })
		).toBeInTheDocument();
		expect(screen.getByText('Visitor activity')).toBeInTheDocument();
		expect(screen.getByRole('link', { name: /Retour à l'évènement/ })).toHaveAttribute(
			'href',
			'/evenement/tdc-2025'
		);
		const email = screen.getByLabelText(/Adresse e-mail/);
		expect(email).toBeEnabled();
		expect(screen.getByRole('link', { name: /vous connecter/ }).getAttribute('href')).toMatch(
			/^\/connexion/
		);

		await user.type(email, 'guest@example.com');
		await user.type(nameField(), 'Guest');
		const number = screen.getByLabelText(/Nombre de personnes/);
		expect(number).toHaveValue(1); // BR-051 default
		await user.clear(number);
		await user.type(number, '3');
		await user.click(screen.getByRole('button', { name: "Je m'inscris" }));

		expect(api_call).toHaveBeenCalledWith('register_attendee', {
			scheduledActivityId: 'sa1',
			locale: 'fr',
			payload: { name: 'Guest', number_of_attendees: 3, email: 'guest@example.com' }
		});
		await waitFor(() => expect(goto).toHaveBeenCalled());
		expect(vi.mocked(goto).mock.calls[0][0]).toMatch(/\/evenement\/tdc-2025$/);
		expect(toasts).toMatchObject([
			{ level: 'success', message: expect.stringMatching(/^Inscription terminée/) }
		]);
	});

	it('prefills the name of a logged-in user and does not send the e-mail (BR-032)', async () => {
		const user = userEvent.setup();
		session.user = ADMIN;
		backend(pageData());
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });

		const email = await screen.findByLabelText(/Adresse e-mail/);
		expect(email).toBeDisabled();
		expect(email).toHaveValue('admin@test.localhost');
		expect(nameField()).toHaveValue('admin');
		await user.click(screen.getByRole('button', { name: "Je m'inscris" }));
		expect(api_call).toHaveBeenCalledWith(
			'register_attendee',
			expect.objectContaining({ payload: { name: 'admin', number_of_attendees: 1 } })
		);
	});

	it('goes back to the event when the activity cannot be registered to (BR-019)', async () => {
		backend(pageData({ scheduled_activity: publicActivity({ can_be_registered_to: false }) }));
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });
		await waitFor(() => expect(goto).toHaveBeenCalled());
		expect(vi.mocked(goto).mock.calls[0][1]).toEqual({ replace: true });
		expect(toasts).toMatchObject([
			{ level: 'danger', message: 'Les inscriptions ne sont pas ouvertes pour cette activité.' }
		]);
		expect(screen.queryByRole('button', { name: "Je m'inscris" })).not.toBeInTheDocument();
	});

	it('goes back to the event when the user is already registered (BR-031)', async () => {
		session.user = ADMIN;
		backend(pageData({ already_registered: true }));
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });
		await waitFor(() => expect(goto).toHaveBeenCalled());
		expect(toasts[0]?.message).toMatch(/Vous avez déjà fait votre inscription pour cette activité/);
	});

	it('shows field and form-level violations (BR-031, OQ-017)', async () => {
		const user = userEvent.setup();
		backend(pageData(), async () => {
			throw new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{ field: '', message: 'event.error.already_registered_to_activity' },
				{ field: 'number_of_attendees', message: 'validators.integer_min', params: { min: 1 } }
			]);
		});
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });
		await user.type(await screen.findByLabelText(/Adresse e-mail/), 'visitor@test.localhost');
		await user.type(nameField(), 'V');
		await user.click(screen.getByRole('button', { name: "Je m'inscris" }));
		expect(await screen.findByRole('alert')).toHaveTextContent(
			/Vous avez déjà fait votre inscription pour cette activité/
		);
		expect(screen.getByLabelText(/Nombre de personnes/)).toHaveClass('is-invalid');
		expect(goto).not.toHaveBeenCalled();
	});

	it('leaves the page when registrations closed in the meantime (conflict)', async () => {
		const user = userEvent.setup();
		backend(pageData(), async () => {
			throw new ApiError('conflict', 'event.error.cannot_register_to_activity', 409);
		});
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });
		await user.type(await screen.findByLabelText(/Adresse e-mail/), 'x@example.com');
		await user.type(nameField(), 'X');
		await user.click(screen.getByRole('button', { name: "Je m'inscris" }));
		await waitFor(() => expect(goto).toHaveBeenCalled());
		expect(vi.mocked(goto).mock.calls[0][1]).toEqual({ replace: true });
	});

	it('shows a not-found error for an unknown or non-public schedule (F-18)', async () => {
		vi.mocked(api_call).mockImplementation(async () => {
			throw new ApiError('not_found', 'errors.not_found', 404);
		});
		render(RegisterAttendeePage, { scheduledActivityId: 'nope' });
		expect(await screen.findByRole('alert')).toHaveTextContent("L'élément demandé n'existe pas.");
	});

	it('helps a visitor whose e-mail already has an account without password (Q-07)', async () => {
		const user = userEvent.setup();
		backend(pageData(), async () => {
			throw new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{
					field: 'email',
					message: 'validators.email_requires_login',
					params: { password_not_set: 1 }
				}
			]);
		});
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });
		await user.type(await screen.findByLabelText(/Adresse e-mail/), 'newbie@example.com');
		await user.type(nameField(), 'Newbie');
		await user.click(screen.getByRole('button', { name: "Je m'inscris" }));
		const resend = await screen.findByRole('button', { name: /choisir mon mot de passe/ });
		vi.mocked(api_call).mockResolvedValueOnce(null);
		await user.click(resend);
		expect(api_call).toHaveBeenCalledWith('resend_set_password_email', {
			email: 'newbie@example.com',
			locale: 'fr'
		});
		expect(await screen.findByText(/un lien pour le choisir a été envoyé/)).toBeInTheDocument();
	});

	it('links to the login and password reset pages for an existing account (Q-07)', async () => {
		const user = userEvent.setup();
		backend(pageData(), async () => {
			throw new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{ field: 'email', message: 'validators.email_requires_login' }
			]);
		});
		render(RegisterAttendeePage, { scheduledActivityId: 'sa1' });
		await user.type(await screen.findByLabelText(/Adresse e-mail/), 'jane@example.com');
		await user.type(nameField(), 'Jane');
		await user.click(screen.getByRole('button', { name: "Je m'inscris" }));
		expect(await screen.findByRole('link', { name: /Mot de passe oublié/ })).toHaveAttribute(
			'href',
			'/mot-de-passe/demande-reinitialisation'
		);
		// QUIRKS-2 N-09: one message, one login link (the generic hint is hidden meanwhile).
		expect(screen.getAllByRole('link', { name: /connecter/ })).toHaveLength(1);
		expect(screen.queryByText(/Vous pouvez également/)).not.toBeInTheDocument();
	});
});
