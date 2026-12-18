import { render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call, ApiError } from '#lib/api.ts';
import RegisterPage from './RegisterPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

async function fill(user: ReturnType<typeof userEvent.setup>) {
	await user.type(screen.getByLabelText(/Nom d'utilisateur/), 'newbie');
	await user.type(screen.getByLabelText(/Adresse e-mail/), 'newbie@example.com');
	await user.type(screen.getByLabelText(/Entrez un mot de passe/), 'Correct horse battery 42!');
	await user.click(screen.getByRole('button', { name: 'Créer un compte' }));
}

describe('RegisterPage (AUTH-006, LEGACY RegistrationControllerTest)', () => {
	beforeEach(() => {
		vi.mocked(api_call).mockReset();
		vi.mocked(goto).mockReset();
	});

	it('shows the localised title and a link to the login page', () => {
		render(RegisterPage);
		expect(screen.getByRole('heading', { name: 'Créer un compte' })).toBeInTheDocument();
		expect(screen.getByRole('link', { name: /connect/i })).toHaveAttribute('href', '/connexion');
	});

	it('registers in the current locale and goes back home', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(null);
		render(RegisterPage);
		await fill(user);
		expect(api_call).toHaveBeenCalledWith('register', {
			payload: {
				username: 'newbie',
				email: 'newbie@example.com',
				password: 'Correct horse battery 42!',
				locale: 'fr'
			}
		});
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/fr'));
	});

	it('shows the violations next to their fields (BR-026, BR-041)', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockImplementation(async () => {
			throw new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{ field: 'username', message: 'validators.username_taken' },
				{ field: 'password', message: 'validators.password_min_length', params: { limit: 6 } }
			]);
		});
		render(RegisterPage);
		await fill(user);
		expect(
			await screen.findByText("Il existe déjà un compte avec ce nom d'utilisateur")
		).toBeInTheDocument();
		expect(
			screen.getByText('Votre mot de passe doit contenir au moins 6 caractères')
		).toBeInTheDocument();
		expect(goto).not.toHaveBeenCalled();
	});

	it('shows a throttling error as a global alert (F-05)', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockImplementation(async () => {
			throw new ApiError('too_many_requests', 'errors.too_many_requests', 429);
		});
		render(RegisterPage);
		await fill(user);
		expect(await screen.findByRole('alert')).toHaveTextContent('Trop de tentatives');
	});
});
