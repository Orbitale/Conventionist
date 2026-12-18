import type { Handle, ServerInit } from '@sveltejs/kit/hooks';
import { pathLocale, paths, resetLinkTarget } from '#lib/components/public/paths.ts';
import { createResetSession, serializeResetCookie } from '#lib/server/auth/reset-session.ts';
import { getDatabase } from '#lib/server/db/index.ts';
import { entityPageStatus, isEntityPagePath } from '#lib/server/missing-page.ts';
import {
	bearerToken,
	clearSessionCookie,
	isAppClient,
	resolveSession,
	SESSION_COOKIE,
	SESSION_HEADER,
	setSessionCookie
} from '#lib/server/auth/session.ts';
import { building } from '$app/env';
import { checkStartupConfig, secureCookies, shouldCheckStartupConfig } from '#lib/server/config.ts';

/**
 * Web target only (static builds have no server).
 *
 * `init` runs once when the web server starts (not in static builds nor while building): it fails
 * fast when the public origin used by the
 * e-mail links (`PUBLIC_URL` / `ORIGIN`) is missing in production (F-01) and warns about risky
 * settings (http origin, default body size limit).
 */
export const init: ServerInit = () => {
	if (!shouldCheckStartupConfig(__APP_TARGET__, building)) {
		return;
	}
	for (const warning of checkStartupConfig()) {
		console.warn(`[conventionist] ${warning}`);
	}
};

/**
 * Security headers of every response (F-17). The Content-Security-Policy itself is configured in
 * `vite.config.js` (`csp`, web target) so that SvelteKit adds the nonce of its inline bootstrap
 * script.
 */
const SECURITY_HEADERS: Record<string, string> = {
	'Referrer-Policy': 'no-referrer',
	'X-Content-Type-Options': 'nosniff',
	'X-Frame-Options': 'DENY'
};

/**
 * Resolves `event.locals.user` from the `conventionist_session` cookie (set by the `login`
 * command, cleared by `logout`, see docs/COMMANDS.md §9); the HTTP API builds the command context
 * from it. A sliding refresh of the session also renews the cookie's Max-Age (F-13).
 *
 * Tauri app on a remote instance (docs/INSTANCES.md §4): without a valid cookie, the session may
 * come from `Authorization: Bearer <token>` (same sessions, same sliding expiry). For requests
 * marked `X-Conventionist-Client: app`, a presented session that is no longer valid is reported
 * cleared with an empty `X-Conventionist-Session` header (unless the endpoint set a new one).
 */
export const handle: Handle = async ({ event, resolve }) => {
	// AUTH-011 (SPEC D-5, legacy `ResetPasswordController::reset`): the token of a reset link is
	// stored in a server-side reset session (HttpOnly cookie) and the browser goes on to the URL
	// without the token, so it never stays in the address bar, the history or the SPA.
	const resetLink = event.request.method === 'GET' ? resetLinkTarget(event.url) : null;
	if (resetLink) {
		const headers = new Headers({ location: resetLink.location, 'cache-control': 'no-store' });
		for (const [name, value] of Object.entries(SECURITY_HEADERS)) {
			headers.set(name, value);
		}
		if (resetLink.token !== null) {
			const value = await createResetSession(await getDatabase(), resetLink.token, new Date());
			headers.append('set-cookie', serializeResetCookie(event.cookies, value, secureCookies()));
		}
		return new Response(null, { status: 303, headers });
	}

	event.locals.user = null;
	event.locals.sessionToken = null;
	const token = event.cookies.get(SESSION_COOKIE);
	if (token) {
		const db = await getDatabase();
		const secure = secureCookies();
		event.locals.user = await resolveSession(db, token, new Date(), () =>
			setSessionCookie(event.cookies, token, secure)
		);
		if (event.locals.user) {
			event.locals.sessionToken = token;
		} else {
			clearSessionCookie(event.cookies, secure);
		}
	}
	// The cookie wins when it is valid; the bearer token is only read otherwise.
	const bearer = event.locals.user ? null : bearerToken(event.request.headers);
	if (bearer) {
		event.locals.user = await resolveSession(await getDatabase(), bearer, new Date());
		event.locals.sessionToken = event.locals.user ? bearer : null;
	}
	const clearedSession =
		!event.locals.user && Boolean(token || bearer) && isAppClient(event.request.headers);
	const withSessionHeader = (response: Response): Response => {
		if (clearedSession && !response.headers.has(SESSION_HEADER)) {
			response.headers.set(SESSION_HEADER, '');
		}
		return response;
	};
	// QUIRKS-2 Q-35: the back office needs a session: anonymous page requests are sent to the login
	// page by the server (303, validated `target`, back here after logging in) instead of an empty
	// page redirected by the client.
	const adminLocale = building ? null : anonymousAdminLocale(event.request.method, event.url);
	if (adminLocale && !event.locals.user) {
		const target = `${event.url.pathname}${event.url.search}`;
		const headers = new Headers({
			location: paths.login(adminLocale, target),
			'cache-control': 'no-store'
		});
		for (const [name, value] of Object.entries(SECURITY_HEADERS)) {
			headers.set(name, value);
		}
		return withSessionHeader(new Response(null, { status: 303, headers }));
	}
	// `<html lang="%lang%">` (src/app.html): the locale of the URL, for server-rendered and
	// prerendered pages (the browser keeps it in sync afterwards, `#lib/i18n`).
	const lang = pathLocale(event.url.pathname);
	let response = await resolve(event, {
		transformPageChunk: ({ html }) => html.replace('%lang%', lang)
	});
	// QUIRKS-1 Q-04: a page naming an entity that does not exist answers 404 (the SPA still shows
	// its "not found" state), instead of a soft 404; SA-03: one the user may not see answers 403.
	if (
		!building &&
		event.request.method === 'GET' &&
		response.status === 200 &&
		isEntityPagePath(event.url.pathname) &&
		(response.headers.get('content-type') ?? '').startsWith('text/html')
	) {
		const status = await entityPageStatus(await getDatabase(), event.url, event.locals.user);
		if (status !== 200) {
			response = new Response(response.body, {
				status,
				statusText: status === 404 ? 'Not Found' : 'Forbidden',
				headers: new Headers(response.headers)
			});
		}
	}
	for (const [name, value] of Object.entries(SECURITY_HEADERS)) {
		if (!response.headers.has(name)) {
			response.headers.set(name, value);
		}
	}
	return withSessionHeader(response);
};

/** Locale of a back-office page request (`GET /{locale}/admin…`), else `null`. */
function anonymousAdminLocale(method: string, url: URL): string | null {
	if (method !== 'GET' && method !== 'HEAD') {
		return null;
	}
	return /^\/(fr|en)\/admin(?:\/|$)/.exec(url.pathname)?.[1] ?? null;
}
