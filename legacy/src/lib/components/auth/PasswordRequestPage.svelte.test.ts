import { render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api_call, ApiError } from '#lib/api.ts';
import PasswordRequestPage from './PasswordRequestPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));

describe('PasswordRequestPage (AUTH-009, BR-042, LEGACY ResetPasswordControllerTest)', () => {
	beforeEach(() => {
		vi.mocked(api_call).mockReset();
	});

	it('disables the button until an e-mail is typed', async () => {
		const user = userEvent.setup();
		render(PasswordRequestPage);
		expect(
			screen.getByRole('heading', { name: 'Réinitialiser votre mot de passe' })
		).toBeInTheDocument();
		const button = screen.getByRole('button', { name: /Demander à réinitialiser/ });
		expect(button).toBeDisabled();
		await user.type(screen.getByLabelText(/Adresse e-mail/), '   ');
		expect(button).toBeDisabled();
	});

	it('always shows the same confirmation, then allows another try', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(null);
		render(PasswordRequestPage);
		await user.type(screen.getByLabelText(/Adresse e-mail/), 'admin@test.localhost');
		await user.click(screen.getByRole('button', { name: /Demander à réinitialiser/ }));
		expect(api_call).toHaveBeenCalledWith('request_password_reset', {
			email: 'admin@test.localhost',
			locale: 'fr'
		});
		expect(
			await screen.findByRole('heading', { name: 'E-mail de réinitialisation envoyé' })
		).toBeInTheDocument();
		expect(screen.getByRole('status')).toHaveTextContent('Si un compte existe avec cette adresse');
		expect(screen.getByRole('link', { name: /Retour à l'accueil/ })).toHaveAttribute('href', '/fr');

		await user.click(screen.getByRole('button', { name: 'Réessayer' }));
		expect(screen.getByLabelText(/Adresse e-mail/)).toHaveValue('');
	});

	it('shows a blank e-mail violation on the field', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockImplementation(async () => {
			throw new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{ field: 'email', message: 'validators.email_blank' }
			]);
		});
		render(PasswordRequestPage);
		await user.type(screen.getByLabelText(/Adresse e-mail/), 'x');
		await user.click(screen.getByRole('button', { name: /Demander à réinitialiser/ }));
		expect(await screen.findByText('Veuillez entrer une adresse e-mail')).toBeInTheDocument();
		expect(screen.queryByRole('status')).not.toBeInTheDocument();
	});
});
