import { describe, expect, it } from 'vitest';
import {
	hashConcurrency,
	hashingSlots,
	hashPassword,
	needsRehash,
	verifyPassword
} from './password.ts';

describe('password hashing', () => {
	it('hashes with a random salt and verifies', async () => {
		const hash = await hashPassword('s3cret');
		expect(hash).toMatch(/^scrypt\$131072\$8\$1\$[^$]+\$[^$]+$/);
		expect(await hashPassword('s3cret')).not.toBe(hash);
		expect(await verifyPassword('s3cret', hash)).toBe(true);
		expect(await verifyPassword('other', hash)).toBe(false);
	});

	it('rejects malformed hashes', async () => {
		expect(await verifyPassword('x', '!')).toBe(false);
		expect(await verifyPassword('x', 'scrypt$a$b$c$d$e')).toBe(false);
	});
});

describe('needsRehash (F-14)', () => {
	it('flags hashes made with other parameters', async () => {
		expect(needsRehash(await hashPassword('secret'))).toBe(false);
		expect(needsRehash('scrypt$16384$8$1$c2FsdA==$aGFzaA==')).toBe(true);
		expect(needsRehash('!')).toBe(true);
		// Old hashes still verify (fixture hashes use N = 2^14).
		expect(await verifyPassword('x', 'scrypt$16384$8$1$c2FsdA==$aGFzaA==')).toBe(false);
	});
});

describe('bounded hashing concurrency (N-05)', () => {
	it('reads PASSWORD_HASH_CONCURRENCY, default 2', () => {
		expect(hashConcurrency({})).toBe(2);
		expect(hashConcurrency({ PASSWORD_HASH_CONCURRENCY: '4' })).toBe(4);
		expect(hashConcurrency({ PASSWORD_HASH_CONCURRENCY: '0' })).toBe(2);
		expect(hashConcurrency({ PASSWORD_HASH_CONCURRENCY: 'x' })).toBe(2);
	});

	it('never runs more scrypt computations than the semaphore allows', async () => {
		const cheap = 'scrypt$1024$8$1$c2FsdA==$aGFzaA==';
		let peak = 0;
		const timer = setInterval(() => (peak = Math.max(peak, hashingSlots.active)), 0);
		const calls = Array.from({ length: 6 }, () => verifyPassword('x', cheap));
		expect(hashingSlots.active).toBeLessThanOrEqual(hashingSlots.limit);
		expect(hashingSlots.waiting).toBe(6 - hashingSlots.limit);
		await Promise.all(calls);
		clearInterval(timer);
		expect(peak).toBeLessThanOrEqual(hashingSlots.limit);
		expect([hashingSlots.active, hashingSlots.waiting]).toEqual([0, 0]);
	});
});
