import type { Cookies } from '@sveltejs/kit';
import type { CommandServices } from '#lib/backend/context.ts';
import { clearResetCookie, RESET_COOKIE } from './auth/reset-session.ts';
import { clearSessionCookie, SESSION_COOKIE, setSessionCookie } from './auth/session.ts';
import { sendVerificationEmail } from './commands/auth.ts';
import { publicOrigin, secureCookies } from './config.ts';

/**
 * Web services of the command context, built per request by the HTTP endpoint:
 * - `session`: the session of the request (cookie, or bearer token of the Tauri app,
 *   docs/INSTANCES.md §4: `request.token`); `set`/`clear` write `Set-Cookie` on the response
 *   (`Secure` when the configured public origin is https, F-13) and, for the Tauri app
 *   (`request.appClient`), report the new token (`''` when cleared) to `request.onSessionHeader`,
 *   which the endpoint turns into the `X-Conventionist-Session` response header;
 * - `resetSession`: the password reset session cookie (AUTH-011, SPEC D-5);
 * - `origin`: base URL of the links in e-mails, from `PUBLIC_URL` / `ORIGIN` only, never from the
 *   request (F-01, `config.ts`);
 * - `onUserAutoCreated`: verification e-mail for accounts created by public forms (OQ-019).
 */
export interface SessionRequest {
	/** Token of the session that authenticated the request (`locals.sessionToken`). */
	token: string | null;
	/** `X-Conventionist-Client: app` (docs/INSTANCES.md §4). */
	appClient: boolean;
	/** Receives the value of the `X-Conventionist-Session` header to send (app clients only). */
	onSessionHeader: (value: string) => void;
}

export function webServices(cookies: Cookies, request?: SessionRequest): CommandServices {
	const origin = publicOrigin();
	const secure = secureCookies(origin);
	const mirror = (value: string) => {
		if (request?.appClient) {
			request.onSessionHeader(value);
		}
	};
	return {
		origin,
		session: {
			token: request ? request.token : (cookies.get(SESSION_COOKIE) ?? null),
			set: (token) => {
				setSessionCookie(cookies, token, secure);
				mirror(token);
			},
			clear: () => {
				clearSessionCookie(cookies, secure);
				mirror('');
			}
		},
		resetSession: {
			token: cookies.get(RESET_COOKIE) ?? null,
			clear: () => clearResetCookie(cookies, secure)
		},
		onUserAutoCreated: (db, user) =>
			sendVerificationEmail(
				{ user: null, mode: 'web', now: () => new Date(), services: { origin } },
				db,
				user,
				// Q-07: the account has no password yet, the link also sets it.
				true
			)
	};
}
