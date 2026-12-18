/**
 * In-memory rate limiting of the web endpoint (F-05), in the spirit of Symfony's
 * `login_throttling` (legacy: 5 attempts per minute per username + IP, plus a global per-IP limit).
 *
 * Throttled commands, **whatever the session** (N-01: a logged-in client must not be able to
 * brute-force another account's password or flood account creation):
 * - `login`: key = lowercased `username` (username or e-mail); the account key is reset by a
 *   successful login;
 * - `verify_email`: key = lowercased `username` (AUTH-008 checks the password, SPEC D-5), else
 *   `token` (set-password mode, Q-07);
 * - `resend_set_password_email`: key = lowercased `email` (Q-07);
 * - `resend_verification_email`: key = lowercased `email` (QUIRKS-2 N-08; none for a logged-in
 *   caller, who can only resend their own link: the per-IP limit still applies);
 * - `register`: key = lowercased `payload.email`;
 * - `request_password_reset`: key = lowercased `email`;
 * - `submit_activity_to_slot`, `register_attendee`: key = lowercased `payload.email` (these forms
 *   create accounts and send verification e-mails to any address).
 *
 * Each call counts in two fixed windows: `account:<command>:<client>:<key>` (limit
 * `RATE_LIMIT_MAX`, default 5) and `ip:<client>` shared by every throttled command (limit
 * `RATE_LIMIT_IP_MAX`, default 25). Window: `RATE_LIMIT_WINDOW` seconds (default 60).
 * `RATE_LIMIT_MAX=0` disables the whole limiter; `RATE_LIMIT_IP_MAX=0` disables only the per-IP
 * limit (N-04: `0` always means "no limit").
 *
 * `<client>` is the IPv4 address, or the /64 prefix of an IPv6 address (N-02: one IPv6 client
 * usually owns a whole /64 and could rotate addresses to get a fresh budget per attempt).
 *
 * Counters live in the Node process: one process per database, as the web target is deployed.
 * The map is bounded (`maxEntries`, default 50,000, about 10 MB): over the cap, expired windows
 * are dropped first, then the least recently started ones (N-02).
 */
import { isIPv4, isIPv6 } from 'node:net';
import type { Env } from './config.ts';

export interface RateLimitConfig {
	/** Per client + account; `0` disables the limiter. */
	max: number;
	/** Per client, all throttled commands together; `0` disables this limit only. */
	ipMax: number;
	windowMs: number;
	/** Hard cap of the counter map (default `DEFAULT_MAX_ENTRIES`). */
	maxEntries?: number;
}

export const DEFAULT_MAX_ENTRIES = 50_000;

/** Expands an IPv6 address to its 8 groups (`null` when it is not a valid IPv6 address). */
function ipv6Groups(address: string): number[] | null {
	let text = address.split('%')[0];
	if (!isIPv6(text)) {
		return null;
	}
	// Trailing embedded IPv4 (`::ffff:1.2.3.4`) → two hexadecimal groups.
	const v4 = /(\d+)\.(\d+)\.(\d+)\.(\d+)$/.exec(text);
	if (v4) {
		const [a, b, c, d] = v4.slice(1).map(Number);
		text =
			text.slice(0, v4.index) + `${((a << 8) | b).toString(16)}:${((c << 8) | d).toString(16)}`;
	}
	const [head, tail] = text.includes('::') ? text.split('::') : [text, undefined];
	const parse = (part: string) => (part === '' ? [] : part.split(':').map((g) => parseInt(g, 16)));
	const left = parse(head);
	if (tail === undefined) {
		return left;
	}
	const right = parse(tail);
	return [...left, ...new Array<number>(8 - left.length - right.length).fill(0), ...right];
}

/**
 * The rate-limiting identity of a client address: IPv4 as is, IPv4-mapped IPv6 as its IPv4,
 * IPv6 reduced to its /64 prefix (`2001:db8:1:2::/64`). Anything else is kept as is.
 */
export function clientKey(address: string): string {
	if (isIPv4(address)) {
		return address;
	}
	const groups = ipv6Groups(address);
	if (!groups) {
		return address;
	}
	if (groups.slice(0, 5).every((g) => g === 0) && groups[5] === 0xffff) {
		return [groups[6] >> 8, groups[6] & 0xff, groups[7] >> 8, groups[7] & 0xff].join('.');
	}
	return `${groups
		.slice(0, 4)
		.map((g) => g.toString(16))
		.join(':')}::/64`;
}

export function rateLimitConfig(env: Env = process.env): RateLimitConfig {
	const int = (value: string | undefined, fallback: number) => {
		const parsed = Number.parseInt(value ?? '', 10);
		return Number.isFinite(parsed) && parsed >= 0 ? parsed : fallback;
	};
	return {
		max: int(env.RATE_LIMIT_MAX, 5),
		ipMax: int(env.RATE_LIMIT_IP_MAX, 25),
		windowMs: int(env.RATE_LIMIT_WINDOW, 60) * 1000
	};
}

/** Throttled commands and the parameter that identifies the account they target. */
const ACCOUNT_KEYS: Record<string, (params: Record<string, unknown>) => unknown> = {
	login: (params) => params.username,
	// AUTH-008 (SPEC D-5): the verification link asks for the password, like the login form; in
	// set-password mode (Q-07) there is no username: the token identifies the account.
	verify_email: (params) => params.username ?? params.token,
	resend_set_password_email: (params) => params.email,
	resend_verification_email: (params) => params.email,
	register: (params) => (params.payload as Record<string, unknown> | undefined)?.email,
	request_password_reset: (params) => params.email,
	submit_activity_to_slot: (params) =>
		(params.payload as Record<string, unknown> | undefined)?.email,
	register_attendee: (params) => (params.payload as Record<string, unknown> | undefined)?.email
};

export function isThrottled(command: string): boolean {
	return Object.hasOwn(ACCOUNT_KEYS, command);
}

interface Window {
	count: number;
	resetAt: number;
}

export class RateLimiter {
	readonly #windows = new Map<string, Window>();

	constructor(private readonly config: RateLimitConfig = rateLimitConfig()) {}

	#keys(command: string, ip: string, params: Record<string, unknown>) {
		const raw = ACCOUNT_KEYS[command]?.(params);
		const account = typeof raw === 'string' ? raw.trim().toLowerCase() : '';
		const client = clientKey(ip);
		return { account: `account:${command}:${client}:${account}`, ip: `ip:${client}` };
	}

	#hit(key: string, limit: number, now: number): number {
		let window = this.#windows.get(key);
		if (!window || window.resetAt <= now) {
			window = { count: 0, resetAt: now + this.config.windowMs };
			// Re-inserted at the end: the map stays ordered by window start (eviction order).
			this.#windows.delete(key);
			this.#windows.set(key, window);
		}
		window.count++;
		return limit > 0 && window.count > limit ? Math.ceil((window.resetAt - now) / 1000) : 0;
	}

	/**
	 * Counts one call. Returns `null` when allowed, else the number of seconds to wait
	 * (`Retry-After`).
	 */
	consume(
		command: string,
		ip: string,
		params: Record<string, unknown>,
		now: number = Date.now()
	): number | null {
		if (this.config.max === 0 || !isThrottled(command)) {
			return null;
		}
		this.#purge(now);
		const keys = this.#keys(command, ip, params);
		const wait = Math.max(
			this.#hit(keys.account, this.config.max, now),
			this.config.ipMax === 0 ? 0 : this.#hit(keys.ip, this.config.ipMax, now)
		);
		return wait > 0 ? wait : null;
	}

	/** Successful login: the account counter starts again (Symfony resets the local limiter). */
	reset(command: string, ip: string, params: Record<string, unknown>): void {
		this.#windows.delete(this.#keys(command, ip, params).account);
	}

	clear(): void {
		this.#windows.clear();
	}

	/** Number of live counters (tests, monitoring). */
	get size(): number {
		return this.#windows.size;
	}

	/**
	 * Keeps room for the two windows of the next call: over the cap, drop the expired windows,
	 * then the oldest ones (a tenth of the cap at once, so a full map is not rescanned per call).
	 */
	#purge(now: number): void {
		const cap = Math.max(2, this.config.maxEntries ?? DEFAULT_MAX_ENTRIES);
		if (this.#windows.size + 2 <= cap) {
			return;
		}
		for (const [key, window] of this.#windows) {
			if (window.resetAt <= now) {
				this.#windows.delete(key);
			}
		}
		if (this.#windows.size + 2 <= cap) {
			return;
		}
		let excess = this.#windows.size + 2 - cap + Math.floor(cap / 10);
		for (const key of this.#windows.keys()) {
			if (excess-- <= 0) {
				break;
			}
			this.#windows.delete(key);
		}
	}
}

/** The endpoint's limiter (one per process). */
export const rateLimiter = new RateLimiter();
