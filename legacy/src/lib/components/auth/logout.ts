import { get } from 'svelte/store';
import { goto } from '$app/navigation';
import { api_call } from '#lib/api.ts';
import { paths } from '#lib/components/public/paths.ts';
import { t } from '#lib/i18n/index.ts';
import { session } from '#lib/stores/session.svelte.ts';
import { toast } from '#lib/toast.svelte.ts';

/**
 * `logout` command (POST, OQ-036), then the public home page of the current locale (AUTH-003) with
 * a "logged out" message. The session is cleared once the home page is shown: clearing it first
 * made the back-office guard send the user to the login page (Q-10).
 */
export async function logout(locale: string): Promise<void> {
	await api_call('logout');
	try {
		await goto(paths.home(locale));
	} finally {
		session.user = null;
	}
	toast(get(t)('nav.logged_out'));
}
