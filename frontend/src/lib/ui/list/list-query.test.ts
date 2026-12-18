import { describe, expect, it } from 'vitest';
import {
	createListState,
	parseListQuery,
	serializeListQuery,
	toApiParams,
	type ListDefinition
} from './list-query.ts';

const definition: ListDefinition = {
	filters: ['status', 'kind'],
	sortable: ['name', 'capacity'],
	defaultSort: { field: 'name', direction: 'asc' }
};

const parse = (search: string) => parseListQuery(new URLSearchParams(search), definition);

describe("état d'une liste dans l'URL (FS RT-06)", () => {
	it('a des valeurs par défaut quand l’URL est nue', () => {
		expect(parse('')).toEqual({
			page: 1,
			pageSize: 30,
			search: '',
			sort: 'name',
			direction: 'asc',
			filters: {}
		});
	});

	it('lit recherche, tri, filtres et page', () => {
		expect(parse('q=salle&sort=-capacity&page=3&perPage=50&status=open&kind=jeu')).toEqual({
			page: 3,
			pageSize: 50,
			search: 'salle',
			sort: 'capacity',
			direction: 'desc',
			filters: { status: 'open', kind: 'jeu' }
		});
	});

	it('ignore les valeurs invalides ou non déclarées, et borne la taille de page à 100 (RT-08)', () => {
		const query = parse('page=-2&perPage=5000&sort=password&intrus=1&status=');
		expect(query.page).toBe(1);
		expect(query.pageSize).toBe(100);
		expect(query.sort).toBe('name');
		expect(query.filters).toEqual({});
		expect(parse('page=abc&perPage=0').page).toBe(1);
		expect(parse('page=abc&perPage=0').pageSize).toBe(30);
	});

	it("n'écrit pas les valeurs par défaut et conserve les paramètres étrangers", () => {
		const current = new URLSearchParams('day=2027-03-27&page=4&q=vieux');
		const query = { ...parse(''), search: 'salle', page: 2, filters: { kind: 'jeu' } };

		expect(serializeListQuery(query, definition, current).toString()).toBe(
			'day=2027-03-27&q=salle&page=2&kind=jeu'
		);
		expect(serializeListQuery(parse(''), definition).toString()).toBe('');
	});

	it('aller-retour URL → état → URL stable', () => {
		const search = 'q=caf%C3%A9&sort=-capacity&page=3&perPage=50&status=open';
		expect(serializeListQuery(parse(search), definition).toString()).toBe(search);
	});

	it("produit les paramètres d'API Platform", () => {
		expect(toApiParams(parse('q=salle&sort=-capacity&page=2&status=open'))).toEqual({
			page: 2,
			itemsPerPage: 30,
			q: 'salle',
			'order[capacity]': 'desc',
			status: 'open'
		});
		expect(toApiParams(parse(''), 'search')).toEqual({
			page: 1,
			itemsPerPage: 30,
			'order[name]': 'asc'
		});
	});

	it('le contrôleur navigue, et tout changement de critère ramène à la page 1', () => {
		let search = '?page=3&q=salle';
		const list = createListState(definition, {
			url: () => ({ search }),
			navigate: (next) => (search = next)
		});

		expect(list.page).toBe(3);
		expect(list.hasCriteria).toBe(true);

		list.setFilter('kind', 'jeu');
		expect(search).toBe('?q=salle&kind=jeu');

		list.setPage(2);
		expect(search).toBe('?q=salle&page=2&kind=jeu');

		list.toggleSort('capacity');
		expect(search).toBe('?q=salle&sort=capacity&kind=jeu');
		list.toggleSort('capacity');
		expect(search).toBe('?q=salle&sort=-capacity&kind=jeu');

		list.setPage(1, 100);
		expect(list.pageSize).toBe(100);

		list.setSearch('');
		list.setFilter('kind', '');
		expect(search).toBe('?sort=-capacity&perPage=100');
		expect(list.hasCriteria).toBe(false);

		list.setSearch('x');
		list.clearFilters();
		expect(search).toBe('?sort=-capacity&perPage=100');
	});
});
