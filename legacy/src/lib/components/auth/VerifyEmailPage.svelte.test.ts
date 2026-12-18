import { render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call, ApiError } from '#lib/api.ts';
import { loadSession, session } from '#lib/stores/session.svelte.ts';
import { ADMIN } from '#lib/components/testing/fixtures.ts';
import VerifyEmailPage from './VerifyEmailPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

const invalidToken = () =>
	new ApiError('validation_failed', 'errors.validation_failed', 422, [
		{ field: 'token', message: 'validators.token_invalid' }
	]);

/**
 * `current_user` answers `user`; `check_email_verification` answers `info` (an account with a
 * password by default); `verify_email` runs `verify`.
 */
function backend(
	user: unknown,
	verify: () => Promise<unknown>,
	info: () => Promise<unknown> = async () => ({ needs_password: false, username: 'jane' })
) {
	vi.mocked(api_call).mockImplementation(async (command: string) => {
		if (command === 'current_user') {
			return user;
		}
		if (command === 'check_email_verification') {
			return info();
		}
		return verify();
	});
}

describe('VerifyEmailPage (AUTH-008, LEGACY RegistrationControllerTest, SPEC D-5)', () => {
	beforeEach(async () => {
		vi.mocked(api_call).mockReset();
		vi.mocked(goto).mockReset();
		session.user = null;
		session.loaded = false;
		// Forget the cached `current_user` of a previous test.
		vi.mocked(api_call).mockResolvedValue(null);
		await loadSession(true);
		vi.mocked(api_call).mockReset();
	});

	it('asks for the credentials, then verifies, logs in and goes to the back office (Q-11)', async () => {
		const user = userEvent.setup();
		backend(null, async () => ADMIN);
		render(VerifyEmailPage, { token: 'abc' });
		expect(
			await screen.findByText('Veuillez vous connecter pour valider votre adresse e-mail.')
		).toBeInTheDocument();
		expect(api_call).not.toHaveBeenCalledWith('verify_email', expect.anything());
		// The account of the token is known: its username is prefilled.
		expect(screen.getByLabelText(/Nom d'utilisateur ou adresse e-mail/)).toHaveValue('jane');
		await user.clear(screen.getByLabelText(/Nom d'utilisateur ou adresse e-mail/));
		await user.type(screen.getByLabelText(/Nom d'utilisateur ou adresse e-mail/), 'jane');
		await user.type(screen.getByLabelText(/Votre mot de passe/), 'secret-password');
		await user.click(screen.getByRole('button', { name: /Se connecter|Connexion/ }));
		expect(api_call).toHaveBeenCalledWith('verify_email', {
			token: 'abc',
			username: 'jane',
			password: 'secret-password'
		});
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/fr/admin'));
		expect(session.user).toEqual(ADMIN);
	});

	it('keeps the form with the error on invalid credentials', async () => {
		const user = userEvent.setup();
		backend(null, async () => {
			throw new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{ field: '', message: 'security.invalid_credentials' }
			]);
		});
		render(VerifyEmailPage, { token: 'abc' });
		await screen.findByLabelText(/Nom d'utilisateur ou adresse e-mail/);
		await user.type(screen.getByLabelText(/Votre mot de passe/), 'wrong');
		await user.click(screen.getByRole('button', { name: /Se connecter|Connexion/ }));
		expect(await screen.findByText('Identifiants invalides.')).toHaveAttribute('role', 'alert');
		expect(screen.getByLabelText(/Votre mot de passe/)).toBeInTheDocument();
		expect(goto).not.toHaveBeenCalled();
	});

	it('reports a token of another account or expired, and links to the registration', async () => {
		const user = userEvent.setup();
		backend(null, async () => {
			throw invalidToken();
		});
		render(VerifyEmailPage, { token: 'old' });
		await screen.findByLabelText(/Nom d'utilisateur ou adresse e-mail/);
		await user.type(screen.getByLabelText(/Votre mot de passe/), 'secret-password');
		await user.click(screen.getByRole('button', { name: /Se connecter|Connexion/ }));
		expect(await screen.findByText('Ce lien est invalide ou a expiré.')).toHaveAttribute(
			'role',
			'alert'
		);
		expect(screen.getByRole('link', { name: 'Créer un compte' })).toHaveAttribute(
			'href',
			'/inscription'
		);
	});

	it('verifies a logged-in user directly (legacy IS_AUTHENTICATED_FULLY)', async () => {
		backend(ADMIN, async () => ADMIN);
		await loadSession(true);
		render(VerifyEmailPage, { token: 'abc' });
		await waitFor(() => expect(api_call).toHaveBeenCalledWith('verify_email', { token: 'abc' }));
		// Q-11: still logged in, straight to the back office.
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/fr/admin'));
	});

	it('does not call the backend without a token', async () => {
		render(VerifyEmailPage, { token: null });
		expect(
			await screen.findByText(
				'Ce lien de confirmation est incomplet : ouvrez à nouveau le lien reçu par e-mail.'
			)
		).toHaveAttribute('role', 'alert');
		expect(api_call).not.toHaveBeenCalled();
	});

	it('reports an unusable link before asking anything', async () => {
		backend(
			null,
			async () => null,
			async () => {
				throw invalidToken();
			}
		);
		render(VerifyEmailPage, { token: 'used' });
		expect(await screen.findByText('Ce lien est invalide ou a expiré.')).toHaveAttribute(
			'role',
			'alert'
		);
		expect(screen.queryByLabelText(/Votre mot de passe/)).not.toBeInTheDocument();
	});

	it('offers a new link, the login and the password reset for a used link (QUIRKS-2 N-08)', async () => {
		const user = userEvent.setup();
		backend(
			null,
			async () => null,
			async () => {
				throw invalidToken();
			}
		);
		render(VerifyEmailPage, { token: 'used' });
		await screen.findByText('Ce lien est invalide ou a expiré.');
		expect(screen.getByRole('link', { name: 'Se connecter' })).toHaveAttribute(
			'href',
			'/connexion'
		);
		expect(screen.getByRole('link', { name: /Mot de passe oublié/ })).toHaveAttribute(
			'href',
			'/mot-de-passe/demande-reinitialisation'
		);
		const send = screen.getByRole('button', { name: "M'envoyer un nouveau lien" });
		await user.click(send);
		expect(api_call).not.toHaveBeenCalledWith('resend_verification_email', expect.anything());
		expect(await screen.findByText('Veuillez entrer une adresse e-mail')).toBeInTheDocument();
		await user.type(screen.getByRole('textbox'), ' jane@example.com ');
		await user.click(send);
		expect(api_call).toHaveBeenCalledWith('resend_verification_email', {
			email: 'jane@example.com',
			locale: 'fr'
		});
		expect(await screen.findByRole('status')).toHaveTextContent(/un nouveau lien lui a été envoyé/);
	});

	it('shows the actions of a logged-in user for a used link (QUIRKS-2 N-08)', async () => {
		const user = userEvent.setup();
		backend(
			ADMIN,
			async () => null,
			async () => {
				throw invalidToken();
			}
		);
		await loadSession(true);
		render(VerifyEmailPage, { token: 'used' });
		await screen.findByText('Ce lien est invalide ou a expiré.');
		expect(screen.getByRole('link', { name: 'Administration' })).toHaveAttribute(
			'href',
			'/fr/admin'
		);
		expect(screen.queryByRole('link', { name: 'Créer un compte' })).not.toBeInTheDocument();
		expect(screen.queryByRole('link', { name: 'Se connecter' })).not.toBeInTheDocument();
		expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
		await user.click(screen.getByRole('button', { name: "M'envoyer un nouveau lien" }));
		expect(api_call).toHaveBeenCalledWith('resend_verification_email', { locale: 'fr' });
	});

	describe('accounts created by a public form (Q-07, Q-08)', () => {
		it('asks for a new password, with the rules, then logs in', async () => {
			const user = userEvent.setup();
			backend(
				null,
				async () => ADMIN,
				async () => ({ needs_password: true, username: 'newbie' })
			);
			render(VerifyEmailPage, { token: 'abc' });
			expect(await screen.findByText(/compte « newbie »/)).toBeInTheDocument();
			expect(
				screen.queryByLabelText(/Nom d'utilisateur ou adresse e-mail/)
			).not.toBeInTheDocument();
			expect(screen.getByText(/contenir au moins 12 caractères/)).toBeInTheDocument();

			// Every broken rule at once, without calling the backend.
			await user.type(screen.getByLabelText(/Nouveau mot de passe/), 'short');
			await user.click(screen.getByRole('button', { name: /Confirmer mon e-mail/ }));
			expect(
				screen.getByText('Votre mot de passe doit contenir au moins 12 caractères')
			).toBeInTheDocument();
			expect(screen.getByText(/Le mot de passe est trop faible/)).toBeInTheDocument();
			expect(screen.getByText('Les mots de passe doivent être identiques.')).toBeInTheDocument();
			expect(api_call).not.toHaveBeenCalledWith('verify_email', expect.anything());

			await user.clear(screen.getByLabelText(/Nouveau mot de passe/));
			await user.type(screen.getByLabelText(/Nouveau mot de passe/), 'Correct horse battery 42!');
			await user.type(
				screen.getByLabelText(/Répétez le mot de passe/),
				'Correct horse battery 42!'
			);
			await user.click(screen.getByRole('button', { name: /Confirmer mon e-mail/ }));
			expect(api_call).toHaveBeenCalledWith('verify_email', {
				token: 'abc',
				newPassword: 'Correct horse battery 42!'
			});
			await waitFor(() => expect(goto).toHaveBeenCalledWith('/fr/admin'));
		});
	});
});
