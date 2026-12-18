import { json, type RequestHandler } from '@sveltejs/kit';
import { executeCommand } from '#lib/backend/commands/index.ts';
import { BackendError, ERROR_STATUS, toBackendError } from '#lib/backend/errors.ts';
import { serverCommands } from '#lib/server/commands/index.ts';
import { getDatabase } from '#lib/server/db/index.ts';
import { isAppClient, SESSION_COOKIE, SESSION_HEADER } from '#lib/server/auth/session.ts';
import { clientAddresses } from '#lib/server/client-address.ts';
import { rateLimiter } from '#lib/server/rate-limit.ts';
import { webServices } from '#lib/server/services.ts';

/**
 * HTTP API of the web target: `POST /api/commands/{command}` with a JSON object body (the command
 * parameters). Success: 200 + JSON result. Failure: `{ error: { code, message, violations? } }`
 * with the status of `ERROR_STATUS` (422 validation, 404 not found / unknown command, 403, 401,
 * 409, 400 bad params, 500 without internals).
 *
 * Cookies: commands receive `ctx.services.session` (`webServices()`); `login` / `logout` set and
 * clear the `conventionist_session` cookie through it (`Set-Cookie` on this JSON response).
 * Tauri app (`X-Conventionist-Client: app`, docs/INSTANCES.md §4): the session may also come from
 * `Authorization: Bearer <token>` (`hooks.server.ts`), and every cookie set / clear is mirrored in
 * the `X-Conventionist-Session` response header (the token, or an empty value).
 *
 * Rate limiting (F-05, N-01): calls of `login`, `register`, `request_password_reset`,
 * `submit_activity_to_slot` and `register_attendee` are counted per client IP and per targeted
 * account, with or without a session (`src/lib/server/rate-limit.ts`); over the limit → 429
 * `too_many_requests` + `Retry-After`.
 *
 * CSRF: only `application/json` bodies are accepted. Browsers cannot send them cross-site without
 * a CORS preflight (which this endpoint never grants), and the session cookie is `SameSite=Lax`.
 */
export const prerender = false;

function failure(error: BackendError, status = ERROR_STATUS[error.code]) {
	return json({ error: error.toJSON() }, { status });
}

export const POST: RequestHandler = async ({
	params,
	request,
	locals,
	cookies,
	getClientAddress
}) => {
	const contentType = request.headers.get('content-type') ?? '';
	if (!/^application\/json\b/i.test(contentType)) {
		return failure(
			new BackendError('invalid_params', 'Content-Type must be application/json'),
			415
		);
	}

	let body: unknown;
	try {
		const text = await request.text();
		body = text.trim() === '' ? {} : JSON.parse(text);
	} catch (error) {
		// adapter-node's BODY_SIZE_LIMIT aborts the body stream with a 413 error (F-06).
		if ((error as { status?: unknown } | null)?.status === 413) {
			return failure(new BackendError('invalid_params', 'errors.payload_too_large'), 413);
		}
		return failure(new BackendError('invalid_params', 'Malformed JSON body'));
	}
	if (typeof body !== 'object' || body === null || Array.isArray(body)) {
		return failure(new BackendError('invalid_params', 'The body must be a JSON object'));
	}

	const command = params.command ?? '';
	// adapter-node: `ADDRESS_HEADER` / `XFF_DEPTH` behind a proxy (README, "Deployment (web)").
	const ip = clientAddresses.resolve(getClientAddress, request.headers);
	// N-01: no exemption for logged-in clients (`consume` ignores the other commands).
	const retryAfter = rateLimiter.consume(command, ip, body as Record<string, unknown>);
	if (retryAfter !== null) {
		const response = failure(new BackendError('too_many_requests', 'errors.too_many_requests'));
		response.headers.set('Retry-After', String(retryAfter));
		return response;
	}

	let sessionHeader: string | null = null;
	const withSessionHeader = (response: Response) => {
		if (sessionHeader !== null) {
			response.headers.set(SESSION_HEADER, sessionHeader);
		}
		return response;
	};

	try {
		const db = await getDatabase();
		const result = await executeCommand(
			command,
			body,
			{
				user: locals.user,
				mode: 'web',
				now: () => new Date(),
				services: webServices(cookies, {
					token: locals.sessionToken ?? cookies.get(SESSION_COOKIE) ?? null,
					appClient: isAppClient(request.headers),
					onSessionHeader: (value) => (sessionHeader = value)
				})
			},
			db,
			serverCommands
		);
		if (command === 'login') {
			rateLimiter.reset(command, ip, body as Record<string, unknown>);
		}
		return withSessionHeader(json(result));
	} catch (error) {
		if (!(error instanceof BackendError)) {
			console.error(`POST /api/commands/${params.command} failed`, error);
		}
		return withSessionHeader(failure(toBackendError(error)));
	}
};
