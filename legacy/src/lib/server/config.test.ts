import { describe, expect, it } from 'vitest';
import {
	checkStartupConfig,
	ConfigError,
	resolvePublicOrigin,
	secureCookies,
	shouldCheckStartupConfig
} from './config.ts';

describe('public origin (F-01)', () => {
	it('uses PUBLIC_URL, then ORIGIN, reduced to an origin', () => {
		expect(
			resolvePublicOrigin({ PUBLIC_URL: 'https://a.example/x', ORIGIN: 'https://b.example' })
		).toBe('https://a.example');
		expect(resolvePublicOrigin({ ORIGIN: 'https://b.example/' })).toBe('https://b.example');
	});

	it('fails in production when nothing is configured', () => {
		expect(() => resolvePublicOrigin({})).toThrow(ConfigError);
		expect(() => resolvePublicOrigin({ NODE_ENV: 'production' })).toThrow(/PUBLIC_URL/);
		expect(() => checkStartupConfig({ NODE_ENV: 'production' })).toThrow(ConfigError);
	});

	it('refuses invalid values', () => {
		expect(() => resolvePublicOrigin({ ORIGIN: 'not a url' })).toThrow(ConfigError);
		expect(() => resolvePublicOrigin({ PUBLIC_URL: 'ftp://x.y' })).toThrow(ConfigError);
	});

	it('falls back to localhost in development only', () => {
		expect(resolvePublicOrigin({ NODE_ENV: 'development' })).toBe('http://localhost:1420');
		expect(resolvePublicOrigin({ NODE_ENV: 'test', PORT: '3000' })).toBe('http://localhost:3000');
	});

	it('derives the Secure cookie flag from the configured origin (F-13)', () => {
		expect(secureCookies('https://a.example')).toBe(true);
		expect(secureCookies('http://localhost:3000')).toBe(false);
	});

	it('warns about an http origin and the default body size limit in production', () => {
		expect(checkStartupConfig({ ORIGIN: 'http://intranet.example' })).toHaveLength(2);
		expect(checkStartupConfig({ ORIGIN: 'https://a.example', BODY_SIZE_LIMIT: '8M' })).toEqual([]);
	});

	it('warns when it looks behind a reverse proxy without ADDRESS_HEADER (N-03)', () => {
		const base = { ORIGIN: 'https://a.example', BODY_SIZE_LIMIT: '8M' };
		for (const env of [{ HOST: '127.0.0.1' }, { HOST: '::1' }, { SOCKET_PATH: '/run/app.sock' }]) {
			const warnings = checkStartupConfig({ ...base, ...env });
			expect(warnings).toHaveLength(1);
			expect(warnings[0]).toMatch(/ADDRESS_HEADER is not set/);
		}
		expect(
			checkStartupConfig({ ...base, HOST: '127.0.0.1', ADDRESS_HEADER: 'X-Forwarded-For' })
		).toEqual([]);
		expect(checkStartupConfig({ ...base, HOST: '0.0.0.0' })).toEqual([]);
	});
});

describe('shouldCheckStartupConfig', () => {
	it('only checks the running web server, never static builds nor the build step', () => {
		expect(shouldCheckStartupConfig('web', false)).toBe(true);
		expect(shouldCheckStartupConfig('web', true)).toBe(false);
		expect(shouldCheckStartupConfig('tauri', false)).toBe(false);
		expect(shouldCheckStartupConfig('demo', false)).toBe(false);
	});
});
