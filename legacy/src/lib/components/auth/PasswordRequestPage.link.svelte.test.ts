import { render, screen } from '@testing-library/svelte';
import { describe, expect, it, vi } from 'vitest';
import PasswordRequestPage from './PasswordRequestPage.svelte';

const location = vi.hoisted(() => ({ url: new URL('http://localhost/mot-de-passe/demande') }));

vi.mock('$app/state', () => ({
	page: {
		get url() {
			return location.url;
		}
	}
}));
vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));

describe('PasswordRequestPage after an unusable reset link (Q-09)', () => {
	it('explains that the link is invalid, expired or already used', () => {
		location.url = new URL('http://localhost/mot-de-passe/demande?error=invalid');
		render(PasswordRequestPage);
		expect(screen.getByRole('alert')).toHaveTextContent(/le lien est invalide ou a expiré/);
		expect(screen.getByRole('alert')).toHaveTextContent(/recevoir un nouveau lien/);
	});

	it('explains that no reset is in progress in this browser', () => {
		location.url = new URL('http://localhost/mot-de-passe/demande?error=no_session');
		render(PasswordRequestPage);
		expect(screen.getByRole('alert')).toBeInTheDocument();
	});

	it('ignores unknown reasons', () => {
		location.url = new URL('http://localhost/mot-de-passe/demande?error=<b>');
		render(PasswordRequestPage);
		expect(screen.queryByRole('alert')).not.toBeInTheDocument();
	});
});
