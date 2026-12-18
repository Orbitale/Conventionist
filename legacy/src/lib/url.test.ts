import { afterEach, describe, expect, it, vi } from 'vitest';

const env = vi.hoisted(() => ({ building: false }));
vi.mock('$app/env', () => ({
	get building() {
		return env.building;
	}
}));
vi.mock('$app/state', () => ({
	page: { url: new URL('http://localhost/fr/admin/rooms/new?floor=f1&x=1') }
}));

const { currentSearch, queryParam } = await import('./url.ts');

describe('query string of the current page', () => {
	afterEach(() => {
		env.building = false;
	});

	it('reads the query in the browser and on the web server', () => {
		expect(currentSearch()).toBe('?floor=f1&x=1');
		expect(queryParam('floor')).toBe('f1');
		expect(queryParam('missing')).toBeNull();
	});

	it('is empty while prerendering (SvelteKit forbids url.search then)', () => {
		env.building = true;
		expect(currentSearch()).toBe('');
		expect(queryParam('floor')).toBeNull();
	});
});
