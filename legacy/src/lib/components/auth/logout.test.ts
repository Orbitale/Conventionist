import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call } from '#lib/api.ts';
import { session } from '#lib/stores/session.svelte.ts';
import { toasts } from '#lib/toast.svelte.ts';
import { logout } from './logout.ts';

vi.mock('$app/navigation', () => ({ goto: vi.fn() }));
vi.mock('#lib/api.ts', () => ({ api_call: vi.fn(), APP_TARGET: 'web' }));

describe('logout (AUTH-003, Q-10)', () => {
	beforeEach(() => {
		toasts.splice(0);
		session.user = {
			id: 'u1',
			username: 'alice',
			email: 'alice@example.com',
			roles: ['ROLE_USER'],
			is_admin: false,
			locale: 'en',
			timezone: 'UTC'
		} as unknown as typeof session.user;
	});

	it('goes to the public home page before clearing the session, then says so', async () => {
		let userDuringNavigation: unknown = 'unset';
		vi.mocked(goto).mockImplementation(async () => {
			userDuringNavigation = session.user;
		});
		vi.mocked(api_call).mockResolvedValue(null);
		await logout('en');
		expect(api_call).toHaveBeenCalledWith('logout');
		expect(goto).toHaveBeenCalledWith('/en');
		// The back-office guard never sees an anonymous session while it is still on screen.
		expect(userDuringNavigation).not.toBeNull();
		expect(session.user).toBeNull();
		expect(toasts.map((toast) => toast.message)).toEqual(['Vous avez été déconnecté·e.']);
	});
});
