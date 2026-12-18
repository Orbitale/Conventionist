import { describe, expect, it } from 'vitest';
import { allPages } from '#lib/account/pages.ts';
import { fetchAll } from '#lib/events/api.ts';
import { distinct } from './hydra.ts';

/** 150 lignes ; une nouvelle arrive en tête entre la lecture des deux pages. */
function shiftingList() {
	let rows = Array.from({ length: 150 }, (_unused, index) => ({ id: `ligne-${index}` }));
	return ({ page, itemsPerPage }: { page: number; itemsPerPage: number }) => {
		const member = rows.slice((page - 1) * itemsPerPage, page * itemsPerPage);
		rows = [{ id: `nouvelle-${page}` }, ...rows];
		return Promise.resolve({ member, totalItems: rows.length - 1 });
	};
}

describe('listes lues page par page', () => {
	it.each([
		['fetchAll', fetchAll],
		['allPages', allPages]
	])(
		'%s : une ligne ajoutée pendant la lecture ne crée ni doublon ni manque',
		async (_name, read) => {
			const ids = (await read<{ id: string }>(shiftingList())).map(({ id }) => id);
			expect(ids).toEqual(Array.from({ length: 150 }, (_unused, index) => `ligne-${index}`));
		}
	);

	it('garde les éléments sans identifiant', () => {
		expect(distinct([{ name: 'a' }, { name: 'a' }])).toHaveLength(2);
	});
});
