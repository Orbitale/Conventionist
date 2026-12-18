import { describe, expect, it, vi } from 'vitest';
import { ClientAddressResolver, UNKNOWN_CLIENT } from './client-address.ts';

describe('ClientAddressResolver (N-03)', () => {
	it('returns the address given by adapter-node without warning', () => {
		const warn = vi.fn();
		const resolver = new ClientAddressResolver({}, warn);
		expect(resolver.resolve(() => '203.0.113.5', new Headers())).toBe('203.0.113.5');
		expect(warn).not.toHaveBeenCalled();
	});

	it('warns once when proxy headers arrive without ADDRESS_HEADER', () => {
		const warn = vi.fn();
		const resolver = new ClientAddressResolver({}, warn);
		for (const header of ['x-forwarded-for', 'forwarded', 'x-real-ip']) {
			resolver.resolve(() => '10.0.0.1', new Headers({ [header]: '198.51.100.1' }));
		}
		expect(warn).toHaveBeenCalledOnce();
		expect(warn.mock.calls[0][0]).toMatch(/ADDRESS_HEADER is not set/);
	});

	it('does not warn about proxy headers once ADDRESS_HEADER is set', () => {
		const warn = vi.fn();
		const resolver = new ClientAddressResolver({ ADDRESS_HEADER: 'X-Forwarded-For' }, warn);
		resolver.resolve(() => '198.51.100.1', new Headers({ 'x-forwarded-for': '198.51.100.1' }));
		expect(warn).not.toHaveBeenCalled();
	});

	it('falls back to one shared unknown client and warns once', () => {
		const warn = vi.fn();
		const resolver = new ClientAddressResolver({ ADDRESS_HEADER: 'X-Forwarded-For' }, warn);
		const throwing = () => {
			throw new Error('Address header was specified with ADDRESS_HEADER but is absent');
		};
		expect(resolver.resolve(throwing, new Headers())).toBe(UNKNOWN_CLIENT);
		expect(resolver.resolve(undefined, new Headers())).toBe(UNKNOWN_CLIENT);
		expect(warn).toHaveBeenCalledOnce();
		expect(warn.mock.calls[0][0]).toMatch(/X-Forwarded-For missing/);
	});
});
