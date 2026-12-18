/**
 * Client IP of a request of the HTTP API, for rate limiting (N-03).
 *
 * adapter-node only trusts proxy headers when `ADDRESS_HEADER` (and `XFF_DEPTH`) are set. Two
 * deployment mistakes are reported once per process on the console:
 * - behind a reverse proxy **without** `ADDRESS_HEADER`, every request comes from the proxy's IP:
 *   all clients share one rate-limit budget (a login DoS). It cannot be detected at startup; it is
 *   detected on the first request that carries `X-Forwarded-For` / `Forwarded` / `X-Real-IP`;
 * - **with** `ADDRESS_HEADER` and a request lacking that header, adapter-node throws: the request
 *   falls back to one shared `'unknown'` client.
 */
import type { Env } from './config.ts';

export const UNKNOWN_CLIENT = 'unknown';

const PROXY_HEADERS = ['x-forwarded-for', 'forwarded', 'x-real-ip'];

export class ClientAddressResolver {
	readonly #warned = new Set<string>();

	constructor(
		private readonly env: Env = process.env,
		private readonly warn: (message: string) => void = (message) =>
			console.warn(`[conventionist] ${message}`)
	) {}

	resolve(getClientAddress: (() => string) | undefined, headers: Headers): string {
		if (!this.env.ADDRESS_HEADER && PROXY_HEADERS.some((name) => headers.has(name))) {
			this.#once(
				'proxy',
				'A request carries proxy headers (X-Forwarded-For / Forwarded / X-Real-IP) but ' +
					'ADDRESS_HEADER is not set: every client is seen with the IP of the proxy and they ' +
					'share one rate-limit budget. Set ADDRESS_HEADER=X-Forwarded-For and XFF_DEPTH ' +
					'(see README, "Deployment (web)").'
			);
		}
		try {
			const address = getClientAddress?.();
			if (address) {
				return address;
			}
		} catch {
			// adapter-node: ADDRESS_HEADER is set but missing from this request.
		}
		this.#once(
			'unknown',
			`The client address of a request is unknown${
				this.env.ADDRESS_HEADER ? ` (header ${this.env.ADDRESS_HEADER} missing)` : ''
			}: such requests share one rate-limit budget. Check the reverse proxy configuration.`
		);
		return UNKNOWN_CLIENT;
	}

	#once(kind: string, message: string): void {
		if (!this.#warned.has(kind)) {
			this.#warned.add(kind);
			this.warn(message);
		}
	}
}

/** The endpoint's resolver (one per process, warnings logged once). */
export const clientAddresses = new ClientAddressResolver();
