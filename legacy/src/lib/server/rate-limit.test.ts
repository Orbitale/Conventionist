import { describe, expect, it } from 'vitest';
import { clientKey, RateLimiter, rateLimitConfig } from './rate-limit.ts';

const config = { max: 5, ipMax: 25, windowMs: 60_000 };
const login = (username: string) => ({ username, password: 'x' });

describe('RateLimiter (F-05)', () => {
	it('reads its configuration from the environment', () => {
		expect(rateLimitConfig({})).toEqual(config);
		expect(
			rateLimitConfig({ RATE_LIMIT_MAX: '3', RATE_LIMIT_IP_MAX: '9', RATE_LIMIT_WINDOW: '10' })
		).toEqual({ max: 3, ipMax: 9, windowMs: 10_000 });
		expect(rateLimitConfig({ RATE_LIMIT_MAX: 'nope' }).max).toBe(5);
	});

	it('allows 5 attempts per account and IP per window, case-insensitively', () => {
		const limiter = new RateLimiter(config);
		for (let i = 0; i < 5; i++) {
			expect(limiter.consume('login', '1.2.3.4', login(i % 2 ? 'Admin' : 'admin'), 0)).toBeNull();
		}
		expect(limiter.consume('login', '1.2.3.4', login('admin'), 1000)).toBe(59);
		// Another account or another IP is not blocked; the window ends.
		expect(limiter.consume('login', '1.2.3.4', login('visitor'), 1000)).toBeNull();
		expect(limiter.consume('login', '5.6.7.8', login('admin'), 1000)).toBeNull();
		expect(limiter.consume('login', '1.2.3.4', login('admin'), 60_000)).toBeNull();
	});

	it('limits an IP across accounts and commands', () => {
		const limiter = new RateLimiter(config);
		for (let i = 0; i < 25; i++) {
			expect(limiter.consume('register', 'ip', { payload: { email: `u${i}@x.y` } }, 0)).toBeNull();
		}
		expect(limiter.consume('request_password_reset', 'ip', { email: 'z@x.y' }, 0)).toBe(60);
	});

	it('resets the account counter after a successful login', () => {
		const limiter = new RateLimiter(config);
		for (let i = 0; i < 5; i++) {
			limiter.consume('login', 'ip', login('admin'), 0);
		}
		limiter.reset('login', 'ip', login('admin'));
		expect(limiter.consume('login', 'ip', login('admin'), 0)).toBeNull();
	});

	it('ignores other commands and can be disabled', () => {
		const limiter = new RateLimiter(config);
		for (let i = 0; i < 50; i++) {
			expect(limiter.consume('list_public_events', 'ip', {}, 0)).toBeNull();
		}
		const disabled = new RateLimiter({ ...config, max: 0 });
		for (let i = 0; i < 50; i++) {
			expect(disabled.consume('login', 'ip', login('admin'), 0)).toBeNull();
		}
	});

	it('treats RATE_LIMIT_IP_MAX=0 as "no per-IP limit" (N-04)', () => {
		const limiter = new RateLimiter({ ...config, ipMax: 0 });
		for (let i = 0; i < 100; i++) {
			expect(limiter.consume('register', 'ip', { payload: { email: `u${i}@x.y` } }, 0)).toBeNull();
		}
		// The per-account limit still applies.
		for (let i = 0; i < 5; i++) {
			limiter.consume('login', 'ip', login('admin'), 0);
		}
		expect(limiter.consume('login', 'ip', login('admin'), 0)).toBe(60);
	});

	it('keys IPv6 clients by /64 and IPv4-mapped addresses by their IPv4 (N-02)', () => {
		expect(clientKey('203.0.113.9')).toBe('203.0.113.9');
		expect(clientKey('2001:db8:1:2:3:4:5:6')).toBe('2001:db8:1:2::/64');
		expect(clientKey('2001:DB8:1:2::abcd')).toBe('2001:db8:1:2::/64');
		expect(clientKey('2001:db8::1')).toBe('2001:db8:0:0::/64');
		expect(clientKey('fe80::1%eth0')).toBe('fe80:0:0:0::/64');
		expect(clientKey('::1')).toBe('0:0:0:0::/64');
		expect(clientKey('::ffff:198.51.100.7')).toBe('198.51.100.7');
		expect(clientKey('unknown')).toBe('unknown');

		const limiter = new RateLimiter(config);
		for (let i = 0; i < 5; i++) {
			expect(limiter.consume('login', `2001:db8:1:2::${i}`, login('admin'), 0)).toBeNull();
		}
		expect(limiter.consume('login', '2001:db8:1:2:a:b:c:d', login('admin'), 0)).toBe(60);
		expect(limiter.consume('login', '2001:db8:1:3::1', login('admin'), 0)).toBeNull();
	});

	it('bounds the number of counters, dropping expired then oldest windows (N-02)', () => {
		const limiter = new RateLimiter({ ...config, maxEntries: 100 });
		for (let i = 0; i < 1000; i++) {
			limiter.consume('login', `10.0.${i >> 8}.${i & 255}`, login(`u${i}`), 0);
			expect(limiter.size).toBeLessThanOrEqual(100);
		}
		// The most recent client is still counted.
		for (let i = 0; i < 4; i++) {
			limiter.consume('login', '10.0.3.231', login('u999'), 0);
		}
		expect(limiter.consume('login', '10.0.3.231', login('u999'), 0)).toBe(60);
		// Expired windows go first.
		const expiring = new RateLimiter({ ...config, maxEntries: 10 });
		for (let i = 0; i < 5; i++) {
			expiring.consume('login', `10.1.0.${i}`, login('a'), 0);
		}
		expiring.consume('login', '10.2.0.1', login('b'), 120_000);
		expect(expiring.size).toBe(2);
	});
});
