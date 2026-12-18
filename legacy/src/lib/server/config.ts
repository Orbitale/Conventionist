/**
 * Runtime configuration of the web target (environment variables, read once).
 *
 * Public origin (F-01): the links of the verification and password-reset e-mails are built from a
 * configured origin, **never** from the request (`Host` / `X-Forwarded-*` headers can be forged,
 * which would let an attacker receive a victim's reset link). `PUBLIC_URL` wins over `ORIGIN`
 * (adapter-node's variable, which also fixes the request URL SvelteKit sees). Outside development
 * (`NODE_ENV` other than `development` / `test`) a missing or invalid value stops the server at
 * startup (`init` hook of `src/hooks.server.ts`).
 */
export type Env = Record<string, string | undefined>;

export class ConfigError extends Error {
	override name = 'ConfigError';
}

/** `vite dev` sets `NODE_ENV=development`, vitest `test`; `node build-web` is production. */
export function isDevelopment(env: Env = process.env): boolean {
	return env.NODE_ENV === 'development' || env.NODE_ENV === 'test';
}

/** Development fallback when no origin is configured (the Vite dev server's port by default). */
export function devOrigin(env: Env = process.env): string {
	return `http://localhost:${env.PORT || 1420}`;
}

/**
 * The public origin (`https://example.com`, no path) from `PUBLIC_URL` or `ORIGIN`. Throws a
 * `ConfigError` when it is missing in production or not an absolute http(s) URL.
 */
export function resolvePublicOrigin(env: Env = process.env): string {
	const name = env.PUBLIC_URL ? 'PUBLIC_URL' : 'ORIGIN';
	const value = (env.PUBLIC_URL || env.ORIGIN || '').trim();
	if (value === '') {
		if (isDevelopment(env)) {
			return devOrigin(env);
		}
		throw new ConfigError(
			'PUBLIC_URL (or ORIGIN) must be set to the public URL of the app, e.g. ' +
				'ORIGIN=https://conventionist.example.com: it is used for the links of the e-mails.'
		);
	}
	let url: URL;
	try {
		url = new URL(value);
	} catch {
		throw new ConfigError(`${name} is not a valid URL: "${value}"`);
	}
	if (url.protocol !== 'https:' && url.protocol !== 'http:') {
		throw new ConfigError(`${name} must be an http(s) URL: "${value}"`);
	}
	return url.origin;
}

let cachedOrigin: string | undefined;

/** Cached `resolvePublicOrigin()` of the process environment. */
export function publicOrigin(): string {
	cachedOrigin ??= resolvePublicOrigin();
	return cachedOrigin;
}

/**
 * F-13: the session cookie is `Secure` whenever the configured public origin is https, whatever
 * the protocol of the request (a proxy may talk plain http to Node). An http origin is only
 * acceptable in development or on localhost.
 */
export function secureCookies(origin: string = publicOrigin()): boolean {
	return new URL(origin).protocol === 'https:';
}

/**
 * The startup check only concerns the running web server: never the static targets (tauri, demo,
 * whose build also evaluates the server hooks while prerendering) nor the build step itself.
 */
export function shouldCheckStartupConfig(target: string, building: boolean): boolean {
	return target === 'web' && !building;
}

/** Checks the configuration at server startup; returns warnings to log. Throws `ConfigError`. */
export function checkStartupConfig(env: Env = process.env): string[] {
	const origin = resolvePublicOrigin(env);
	const warnings: string[] = [];
	if (isDevelopment(env)) {
		return warnings;
	}
	const host = new URL(origin).hostname;
	if (!secureCookies(origin) && host !== 'localhost' && host !== '127.0.0.1') {
		warnings.push(
			`The public origin ${origin} is not https: session cookies are sent without "Secure".`
		);
	}
	// N-03: listening on loopback or a Unix socket means a reverse proxy is in front; without
	// ADDRESS_HEADER every client would share the proxy's IP (and one rate-limit budget).
	const loopback = ['127.0.0.1', 'localhost', '::1'].includes((env.HOST ?? '').trim());
	if (!env.ADDRESS_HEADER && (loopback || env.SOCKET_PATH)) {
		warnings.push(
			`The server listens on ${env.SOCKET_PATH ? 'a Unix socket' : env.HOST}, as behind a ` +
				'reverse proxy, but ADDRESS_HEADER is not set: every client gets the IP of the proxy ' +
				'and all share one rate-limit budget. Set ADDRESS_HEADER=X-Forwarded-For and XFF_DEPTH ' +
				'(see README, "Deployment (web)").'
		);
	}
	if (!env.BODY_SIZE_LIMIT) {
		warnings.push(
			'BODY_SIZE_LIMIT is not set: adapter-node rejects bodies over 512K, so venue maps over ' +
				'about 380 KB fail. Use BODY_SIZE_LIMIT=8M (see README).'
		);
	}
	return warnings;
}
