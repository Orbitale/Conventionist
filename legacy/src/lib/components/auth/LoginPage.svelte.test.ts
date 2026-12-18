import { render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call, ApiError } from '#lib/api.ts';
import { ADMIN } from '#lib/components/testing/fixtures.ts';
import { session } from '#lib/stores/session.svelte.ts';
import LoginPage from './LoginPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

async function login(target: string | null) {
	const user = userEvent.setup();
	render(LoginPage, { props: { target } });
	await user.type(screen.getByLabelText(/Nom d'utilisateur ou adresse e-mail/), 'admin');
	await user.type(screen.getByLabelText(/Votre mot de passe/), 'secret');
	await user.click(screen.getByRole('button', { name: 'Se connecter' }));
}

describe('LoginPage (AUTH-001, AUTH-002)', () => {
	beforeEach(() => {
		session.user = null;
		session.loaded = true;
		vi.mocked(goto).mockReset();
		vi.mocked(api_call).mockReset();
	});

	it('logs in and goes back to the validated target', async () => {
		vi.mocked(api_call).mockResolvedValue(ADMIN);
		await login('/admin/venues?page=2');
		expect(api_call).toHaveBeenCalledWith('login', { username: 'admin', password: 'secret' });
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/admin/venues?page=2'));
		expect(session.user).toEqual(ADMIN);
	});

	it('ignores off-site targets (OQ-023, OQ-035)', async () => {
		vi.mocked(api_call).mockResolvedValue(ADMIN);
		await login('//evil.example/phish');
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/fr/admin'));
	});

	it('shows the invalid-credentials error', async () => {
		vi.mocked(api_call).mockRejectedValue(
			new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{ field: '', message: 'security.invalid_credentials' }
			])
		);
		await login(null);
		expect(await screen.findByRole('alert')).toHaveTextContent('Identifiants invalides.');
		expect(goto).not.toHaveBeenCalled();
	});
});
