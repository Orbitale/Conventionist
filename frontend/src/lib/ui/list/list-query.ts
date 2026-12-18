/**
 * État d'une liste DANS L'URL (FS RT-06) : recherche, tri, filtres et page courante. L'URL est la
 * seule source de vérité : elle se partage, se recharge et survit au bouton Retour.
 *
 * Paramètres d'URL de la page : `q`, `sort` (`name` ou `-name`), `page`, `perPage`, et un
 * paramètre par filtre déclaré. Les valeurs par défaut ne sont pas écrites dans l'URL.
 */
export const DEFAULT_PAGE_SIZE = 30;
export const MAX_PAGE_SIZE = 100;
export const PAGE_SIZES = [30, 50, 100] as const;

export type SortDirection = 'asc' | 'desc';

export type ListQuery = {
	page: number;
	pageSize: number;
	search: string;
	sort: string | null;
	direction: SortDirection;
	/** Filtres actifs seulement (valeur non vide). */
	filters: Record<string, string>;
};

export type ListDefinition = {
	/** Noms des filtres déclarés ; tout autre paramètre d'URL est ignoré (et conservé). */
	filters?: readonly string[];
	/** Colonnes triables ; un tri demandé hors de cette liste est ignoré. */
	sortable?: readonly string[];
	defaultSort?: { field: string; direction: SortDirection };
	defaultPageSize?: number;
};

const RESERVED = new Set(['q', 'sort', 'page', 'perPage']);

function positiveInt(raw: string | null, fallback: number): number {
	if (raw === null || !/^\d+$/.test(raw)) return fallback;
	const value = Number(raw);
	return value >= 1 ? value : fallback;
}

export function parseListQuery(
	params: URLSearchParams,
	definition: ListDefinition = {}
): ListQuery {
	const defaultPageSize = definition.defaultPageSize ?? DEFAULT_PAGE_SIZE;
	const pageSize = Math.min(positiveInt(params.get('perPage'), defaultPageSize), MAX_PAGE_SIZE);

	let sort = definition.defaultSort?.field ?? null;
	let direction: SortDirection = definition.defaultSort?.direction ?? 'asc';
	const rawSort = params.get('sort');
	if (rawSort) {
		const field = rawSort.replace(/^-/, '');
		if (!definition.sortable || definition.sortable.includes(field)) {
			sort = field;
			direction = rawSort.startsWith('-') ? 'desc' : 'asc';
		}
	}

	const filters: Record<string, string> = {};
	for (const name of definition.filters ?? []) {
		if (RESERVED.has(name)) continue;
		const value = params.get(name);
		if (value !== null && value !== '') filters[name] = value;
	}

	return {
		page: positiveInt(params.get('page'), 1),
		pageSize,
		search: params.get('q') ?? '',
		sort,
		direction,
		filters
	};
}

/**
 * Écrit l'état dans des paramètres d'URL. Les paramètres étrangers à la liste présents dans
 * `current` (onglet, jour…) sont conservés.
 */
export function serializeListQuery(
	query: ListQuery,
	definition: ListDefinition = {},
	current: URLSearchParams = new URLSearchParams()
): URLSearchParams {
	const params = new URLSearchParams(current);
	for (const name of [...RESERVED, ...(definition.filters ?? [])]) params.delete(name);

	if (query.search !== '') params.set('q', query.search);
	const isDefaultSort =
		query.sort === (definition.defaultSort?.field ?? null) &&
		query.direction === (definition.defaultSort?.direction ?? 'asc');
	if (query.sort && !isDefaultSort) {
		params.set('sort', query.direction === 'desc' ? `-${query.sort}` : query.sort);
	}
	if (query.page > 1) params.set('page', String(query.page));
	if (query.pageSize !== (definition.defaultPageSize ?? DEFAULT_PAGE_SIZE)) {
		params.set('perPage', String(query.pageSize));
	}
	for (const name of definition.filters ?? []) {
		const value = query.filters[name];
		if (value !== undefined && value !== '') params.set(name, value);
	}
	return params;
}

/**
 * Paramètres de l'appel d'API (API Platform) : `page`, `itemsPerPage`, `order[champ]`, la
 * recherche sous `searchParam`, et les filtres sous leur nom.
 */
export function toApiParams(query: ListQuery, searchParam = 'q'): Record<string, string | number> {
	const params: Record<string, string | number> = {
		page: query.page,
		itemsPerPage: query.pageSize
	};
	if (query.search !== '') params[searchParam] = query.search;
	if (query.sort) params[`order[${query.sort}]`] = query.direction;
	for (const [name, value] of Object.entries(query.filters)) params[name] = value;
	return params;
}

/** Contrôleur de liste : lit l'URL, et navigue pour la changer. */
export type ListState = ListQuery & {
	readonly definition: ListDefinition;
	/** Paramètres à passer au client généré. */
	apiParams(searchParam?: string): Record<string, string | number>;
	setSearch(search: string): void;
	setPage(page: number, pageSize?: number): void;
	/** Trie par ce champ ; un second appel sur le même champ inverse le sens. */
	toggleSort(field: string): void;
	setFilter(name: string, value: string): void;
	clearFilters(): void;
	readonly hasCriteria: boolean;
};

/**
 * Crée le contrôleur à partir d'une lecture de l'URL et d'une fonction de navigation.
 * Dans une page SvelteKit, utiliser `useListState()` (`list/use-list-state.svelte.ts`).
 */
export function createListState(
	definition: ListDefinition,
	io: { url: () => { search: string }; navigate: (search: string) => void }
): ListState {
	const read = () => parseListQuery(new URLSearchParams(io.url().search), definition);
	const write = (next: ListQuery) => {
		const search = serializeListQuery(
			next,
			definition,
			new URLSearchParams(io.url().search)
		).toString();
		io.navigate(search === '' ? '' : `?${search}`);
	};

	return {
		definition,
		get page() {
			return read().page;
		},
		get pageSize() {
			return read().pageSize;
		},
		get search() {
			return read().search;
		},
		get sort() {
			return read().sort;
		},
		get direction() {
			return read().direction;
		},
		get filters() {
			return read().filters;
		},
		get hasCriteria() {
			const query = read();
			return query.search !== '' || Object.keys(query.filters).length > 0;
		},
		apiParams(searchParam) {
			return toApiParams(read(), searchParam);
		},
		// Tout changement de critère ramène à la première page.
		setSearch(search) {
			if (search === read().search) return;
			write({ ...read(), search, page: 1 });
		},
		setPage(page, pageSize) {
			const query = read();
			const size = pageSize ?? query.pageSize;
			write({ ...query, pageSize: size, page: size === query.pageSize ? page : 1 });
		},
		toggleSort(field) {
			const query = read();
			const direction: SortDirection =
				query.sort === field && query.direction === 'asc' ? 'desc' : 'asc';
			write({ ...query, sort: field, direction, page: 1 });
		},
		setFilter(name, value) {
			const query = read();
			const filters = { ...query.filters };
			if (value === '') delete filters[name];
			else filters[name] = value;
			write({ ...query, filters, page: 1 });
		},
		clearFilters() {
			write({ ...read(), filters: {}, search: '', page: 1 });
		}
	};
}
