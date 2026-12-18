/**
 * F-17: the secret token of the e-mail verification link does not stay in the address bar nor in
 * the history: the page reads it once, keeps it in memory for the login form (AUTH-008) and
 * replaces the URL by one without it. The web target also sends `Referrer-Policy: no-referrer`
 * (`hooks.server.ts`). Password reset links never reach the SPA with their token: the web server
 * exchanges them for a server-side reset session (AUTH-011, SPEC D-5).
 */

/** The same URL without its `token` query parameter. */
export function withoutToken(url: URL): URL {
	const copy = new URL(url);
	copy.searchParams.delete('token');
	return copy;
}
