import { randomBytes, scrypt as scryptCallback, timingSafeEqual } from 'node:crypto';
import { Semaphore } from '../semaphore.ts';

/**
 * Password hashes are stored as `scrypt$N$r$p$<salt base64>$<hash base64>` so that the cost
 * parameters can be raised later without invalidating existing hashes: `login` rehashes a hash
 * made with other parameters (`needsRehash`). F-14: N = 2^17, r = 8, p = 1 (OWASP baseline, kept:
 * lowering it would weaken offline cracking resistance of a leaked database).
 *
 * Memory (N-05): one hash needs 128 * N * r = 128 MiB. libuv would run 4 of them at once (its
 * thread pool), and login, register, reset and the dummy hash of unknown users all hash, so a burst
 * could take ~512 MiB. Hashing goes through a semaphore of `PASSWORD_HASH_CONCURRENCY` slots
 * (default 2, i.e. ~256 MiB at peak); extra calls wait their turn (the rate limiter bounds how many
 * can queue per client).
 */
const N = 131072;
const R = 8;
const P = 1;
const KEY_LENGTH = 64;

export function hashConcurrency(env: Record<string, string | undefined> = process.env): number {
	const value = Number.parseInt(env.PASSWORD_HASH_CONCURRENCY ?? '', 10);
	return Number.isInteger(value) && value >= 1 ? value : 2;
}

/** Bounds the scrypt computations running at the same time (N-05). */
export const hashingSlots = new Semaphore(hashConcurrency());

function scrypt(password: string, salt: Buffer, n: number, r: number, p: number): Promise<Buffer> {
	return hashingSlots.run(() => rawScrypt(password, salt, n, r, p));
}

function rawScrypt(
	password: string,
	salt: Buffer,
	n: number,
	r: number,
	p: number
): Promise<Buffer> {
	return new Promise((resolve, reject) => {
		scryptCallback(
			password.normalize('NFKC'),
			salt,
			KEY_LENGTH,
			{ N: n, r, p, maxmem: 256 * n * r },
			(error, key) => (error ? reject(error) : resolve(key))
		);
	});
}

export async function hashPassword(password: string): Promise<string> {
	const salt = randomBytes(16);
	const hash = await scrypt(password, salt, N, R, P);
	return ['scrypt', N, R, P, salt.toString('base64'), hash.toString('base64')].join('$');
}

export async function verifyPassword(password: string, stored: string): Promise<boolean> {
	const parts = stored.split('$');
	if (parts.length !== 6 || parts[0] !== 'scrypt') {
		return false;
	}
	const [n, r, p] = parts.slice(1, 4).map(Number);
	if (![n, r, p].every(Number.isSafeInteger)) {
		return false;
	}
	const expected = Buffer.from(parts[5], 'base64');
	const actual = await scrypt(password, Buffer.from(parts[4], 'base64'), n, r, p);
	return expected.length === actual.length && timingSafeEqual(expected, actual);
}

/** The stored hash was made with other parameters than the current ones (rehash after login). */
export function needsRehash(stored: string): boolean {
	const parts = stored.split('$');
	return (
		parts.length !== 6 ||
		parts[0] !== 'scrypt' ||
		Number(parts[1]) !== N ||
		Number(parts[2]) !== R ||
		Number(parts[3]) !== P
	);
}
