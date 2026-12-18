import { render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call, ApiError } from '#lib/api.ts';
import PasswordResetPage from './PasswordResetPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

describe('PasswordResetPage (AUTH-011)', () => {
	beforeEach(() => {
		vi.mocked(api_call).mockReset();
		vi.mocked(goto).mockReset();
	});

	it('checks that both passwords match before calling the backend', async () => {
		const user = userEvent.setup();
		render(PasswordResetPage);
		await user.type(screen.getByLabelText(/Nouveau mot de passe/), 'Correct horse battery 42!');
		await user.type(screen.getByLabelText(/Répétez le mot de passe/), 'Correct horse battery 42?');
		await user.click(screen.getByRole('button', { name: /Réinitialiser|Enregistrer|Envoyer/ }));
		expect(
			await screen.findByText('Les mots de passe doivent être identiques.')
		).toBeInTheDocument();
		expect(api_call).not.toHaveBeenCalled();
	});

	it('resets the password without sending any token and goes to the home page (legacy)', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(null);
		render(PasswordResetPage);
		await user.type(screen.getByLabelText(/Nouveau mot de passe/), 'Correct horse battery 42!');
		await user.type(screen.getByLabelText(/Répétez le mot de passe/), 'Correct horse battery 42!');
		await user.click(screen.getByRole('button', { name: /Réinitialiser|Enregistrer|Envoyer/ }));
		expect(api_call).toHaveBeenCalledWith('reset_password', {
			password: 'Correct horse battery 42!'
		});
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/fr'));
	});

	it('shows an expired-token error with a link to a new request', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockRejectedValue(
			new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{ field: 'token', message: 'registration.verify.invalid' }
			])
		);
		render(PasswordResetPage);
		await user.type(screen.getByLabelText(/Nouveau mot de passe/), 'Correct horse battery 42!');
		await user.type(screen.getByLabelText(/Répétez le mot de passe/), 'Correct horse battery 42!');
		await user.click(screen.getByRole('button', { name: /Réinitialiser|Enregistrer|Envoyer/ }));
		expect(await screen.findByRole('alert')).toHaveTextContent('invalide ou a expiré');
		expect(screen.getByRole('link', { name: 'Réessayer' })).toHaveAttribute(
			'href',
			'/mot-de-passe/demande-reinitialisation'
		);
	});
});

describe('PasswordResetPage password rules (Q-08)', () => {
	it('shows the rules upfront and every broken rule at once', async () => {
		const user = userEvent.setup();
		render(PasswordResetPage);
		expect(screen.getByText(/contenir au moins 12 caractères/)).toBeInTheDocument();
		expect(screen.getByText(/être difficile à deviner/)).toBeInTheDocument();
		await user.type(screen.getByLabelText(/Nouveau mot de passe/), 'short');
		await user.type(screen.getByLabelText(/Répétez le mot de passe/), 'other');
		await user.click(screen.getByRole('button', { name: /Réinitialiser/ }));
		expect(
			screen.getByText('Votre mot de passe doit contenir au moins 12 caractères')
		).toBeInTheDocument();
		expect(screen.getByText(/Le mot de passe est trop faible/)).toBeInTheDocument();
		expect(screen.getByText('Les mots de passe doivent être identiques.')).toBeInTheDocument();
		expect(api_call).not.toHaveBeenCalled();
	});
});
