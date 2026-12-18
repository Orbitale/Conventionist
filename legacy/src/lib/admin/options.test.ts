import { describe, expect, it, vi } from 'vitest';
import { api_call } from '#lib/api.ts';
import { listAll, refName, toOptions } from './options.ts';

vi.mock('#lib/api.ts', () => ({ api_call: vi.fn() }));

describe('admin options', () => {
	it('maps refs to select options', () => {
		expect(
			toOptions([
				{ id: '1', name: 'A' },
				{ id: '2', name: 'B', label: 'X - B' }
			])
		).toEqual([
			{ value: '1', label: 'A' },
			{ value: '2', label: 'X - B' }
		]);
		expect(refName([{ id: '1', name: 'A' }], '1')).toBe('A');
		expect(refName([], '1')).toBe('');
	});

	it('loads every page of a list command', async () => {
		vi.mocked(api_call)
			.mockResolvedValueOnce({
				items: Array(100).fill({ id: 'x' }),
				total: 150,
				page: 1,
				per_page: 100
			})
			.mockResolvedValueOnce({
				items: Array(50).fill({ id: 'y' }),
				total: 150,
				page: 2,
				per_page: 100
			});
		const items = await listAll('list_rooms', { venueId: 'v' });
		expect(items).toHaveLength(150);
		expect(api_call).toHaveBeenNthCalledWith(2, 'list_rooms', {
			venueId: 'v',
			page: 2,
			perPage: 100
		});
	});
});
