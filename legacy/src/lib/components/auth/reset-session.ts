import { redirect } from '@sveltejs/kit';
import { browser } from '$app/env';
import { api_call, ApiError } from '#lib/api.ts';
import { paths } from '#lib/components/public/paths.ts';
import { emailLinkSite } from './guard.ts';

/** Reasons a reset link cannot be used, shown by the request page (`?error=`, Q-09). */
export const RESET_LINK_ERRORS = ['invalid', 'no_session'] as const;
export type ResetLinkError = (typeof RESET_LINK_ERRORS)[number];

export function resetLinkError(value: string | null | undefined): ResetLinkError | null {
	return (RESET_LINK_ERRORS as readonly string[]).includes(value ?? '')
		? (value as ResetLinkError)
		: null;
}

/**
 * Load of the token-less password reset page (AUTH-011, SPEC D-5), like legacy
 * `ResetPasswordController::reset`: without reset session (the e-mail link was not opened in this
 * browser, or more than 15 minutes ago) or with an invalid, expired or already used token → back
 * to the request page (AUTH-009), which explains why (`?error=no_session|invalid`). The legacy
 * flash message was lost in the redirect (Q-09): the reason now travels in the URL.
 *
 * The Tauri app on a remote instance has no reset session (browser cookie): resolves to the
 * address of this page (`path`) on the instance's website instead (docs/INSTANCES.md §4).
 */
export async function requireResetSession(
	locale: string,
	path = paths.passwordReset(locale)
): Promise<string | undefined> {
	const site = await emailLinkSite(path);
	if (site !== null) {
		return site;
	}
	if (!browser) {
		// Server render: the reset session is checked by the browser (load re-runs on hydration).
		return;
	}
	try {
		await api_call('check_password_reset');
	} catch (e) {
		if (e instanceof ApiError && e.code === 'not_found') {
			redirect(307, `${paths.passwordRequest(locale)}?error=no_session`);
		}
		if (e instanceof ApiError && e.code === 'validation_failed') {
			redirect(307, `${paths.passwordRequest(locale)}?error=invalid`);
		}
		throw e;
	}
}
