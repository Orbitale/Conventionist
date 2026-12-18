import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import { errorFromResponse, OfflineError } from '#lib/api/errors.ts';
import { setupI18n } from '#lib/i18n/index.ts';
import { resetNetworkForTests } from '#lib/offline/network.svelte.ts';
import ListHarness from '../testing/ListHarness.svelte';

type Row = { id: string; name: string; capacity: number };
type Params = Record<string, string | number>;

const ROWS: Row[] = Array.from({ length: 65 }, (_unused, index) => ({
	id: String(index + 1),
	name: `Salle ${String(index + 1).padStart(2, '0')}`,
	capacity: 10 + index
}));

/** Petit serveur : recherche, tri et pagination, comme API Platform. */
function server(rows = ROWS) {
	const calls: Params[] = [];
	const load = async (params: Params) => {
		calls.push(params);
		let found = rows.filter((row) =>
			row.name.toLowerCase().includes(String(params.q ?? '').toLowerCase())
		);
		if (params['order[capacity]']) {
			found = [...found].sort((a, b) =>
				params['order[capacity]'] === 'asc' ? a.capacity - b.capacity : b.capacity - a.capacity
			);
		}
		const size = Number(params.itemsPerPage);
		const start = (Number(params.page) - 1) * size;
		return { member: found.slice(start, start + size), totalItems: found.length };
	};
	return { calls, load };
}

const url = () => page.getByTestId('url');
const bodyRows = () => document.querySelectorAll('tbody tr').length;

beforeEach(() => {
	resetNetworkForTests();
	setupI18n('fr');
});
afterEach(() => resetNetworkForTests());

describe('DataList (FS RT-06, RT-05)', () => {
	it('affiche la première page, le nombre total annoncé et un tableau nommé', async () => {
		const { load, calls } = server();
		await render(ListHarness, { load });

		await expect
			.poll(() => page.getByTestId('list-total').query()?.textContent ?? '')
			.toMatch(/65 résultats/);
		await expect.element(page.getByTestId('list-total')).toHaveAttribute('role', 'status');
		await expect.element(page.getByRole('table', { name: 'Salles' })).toBeVisible();
		expect(bodyRows()).toBe(30);
		expect(calls[0]).toEqual({ page: 1, itemsPerPage: 30, 'order[name]': 'asc' });
		expect(
			page.getByRole('columnheader', { name: /Nom/ }).element().getAttribute('aria-sort')
		).toBe('ascending');
	});

	it('le tri est un vrai bouton, écrit dans l’URL, et bascule', async () => {
		const { load, calls } = server();
		await render(ListHarness, { load });
		await expect
			.poll(() => page.getByTestId('list-total').query()?.textContent ?? '')
			.toMatch(/65/);

		await page.getByTestId('sort-capacity').click();
		await expect.poll(() => url().query()?.textContent ?? '').toMatch(/\?sort=capacity/);
		await expect
			.element(page.getByRole('columnheader', { name: /Capacité/ }))
			.toHaveAttribute('aria-sort', 'ascending');

		await page.getByTestId('sort-capacity').click();
		await expect.poll(() => url().query()?.textContent ?? '').toMatch(/\?sort=-capacity/);
		await expect
			.element(page.getByRole('columnheader', { name: /Capacité/ }))
			.toHaveAttribute('aria-sort', 'descending');
		await expect.element(page.getByRole('cell', { name: 'Salle 65' })).toBeVisible();
		expect(calls.at(-1)).toMatchObject({ 'order[capacity]': 'desc', page: 1 });
	});

	it('la pagination est écrite dans l’URL et relit l’API', async () => {
		const { load, calls } = server();
		await render(ListHarness, { load });
		await expect
			.poll(() => page.getByTestId('list-total').query()?.textContent ?? '')
			.toMatch(/65/);

		// Sans la feuille de style Carbon, l'infobulle du bouton « suivante » gêne le clic : on passe
		// par le sélecteur de page (le bouton est couvert par les tests de bout en bout).
		await page.getByLabelText('Page, sur 3').selectOptions('2');

		await expect.poll(() => url().query()?.textContent ?? '').toMatch(/\?page=2/);
		await expect.element(page.getByRole('cell', { name: 'Salle 31' })).toBeVisible();
		expect(calls.at(-1)).toMatchObject({ page: 2, itemsPerPage: 30 });
	});

	it('la recherche est écrite dans l’URL et ramène à la première page', async () => {
		const { load, calls } = server();
		await render(ListHarness, { load, initialSearch: '?page=2' });
		await expect.element(page.getByRole('cell', { name: 'Salle 31' })).toBeVisible();

		await page.getByRole('searchbox').fill('Salle 0');

		await expect.poll(() => url().query()?.textContent ?? '').toMatch(/\?q=Salle\+0/);
		await expect
			.poll(() => page.getByTestId('list-total').query()?.textContent ?? '')
			.toMatch(/9 résultats/);
		expect(calls.at(-1)).toMatchObject({ q: 'Salle 0', page: 1 });
	});

	it('l’état de la liste est restauré depuis l’URL (retour arrière, lien partagé)', async () => {
		const { load, calls } = server();
		await render(ListHarness, { load, initialSearch: '?q=Salle&sort=-capacity&page=3' });

		await expect.element(page.getByRole('searchbox')).toHaveValue('Salle');
		await expect.element(page.getByRole('cell', { name: 'Salle 05' })).toBeVisible();
		expect(calls[0]).toEqual({
			page: 3,
			itemsPerPage: 30,
			q: 'Salle',
			'order[capacity]': 'desc'
		});
	});

	it('distingue « aucun résultat pour ces critères » de « rien encore »', async () => {
		const empty = server([]);
		const first = await render(ListHarness, { load: empty.load });
		await expect.element(page.getByText('Aucune salle pour l’instant')).toBeVisible();
		await first.unmount();

		const { load } = server();
		await render(ListHarness, { load, initialSearch: '?q=introuvable' });
		await expect.element(page.getByText('Modifiez la recherche ou les filtres.')).toBeVisible();

		await page.getByRole('button', { name: 'Réinitialiser les filtres' }).click();
		await expect
			.poll(() => page.getByTestId('list-total').query()?.textContent ?? '')
			.toMatch(/65 résultats/);
	});

	it('erreur de chargement : message et « Réessayer »', async () => {
		let fail = true;
		const { load } = server();
		await render(ListHarness, {
			load: async (params: Params) => {
				if (fail) throw errorFromResponse(500, {});
				return load(params);
			}
		});

		await expect.element(page.getByTestId('error-state')).toBeVisible();
		fail = false;
		await page.getByTestId('error-state').getByRole('button').click();

		await expect
			.poll(() => page.getByTestId('list-total').query()?.textContent ?? '')
			.toMatch(/65 résultats/);
	});

	it('hors ligne sans cache : composant « non disponible hors ligne » ; relu au retour en ligne', async () => {
		let offline = true;
		const { load } = server();
		await render(ListHarness, {
			load: async (params: Params) => {
				if (offline) throw new OfflineError('not-cached');
				return load(params);
			}
		});

		await expect.element(page.getByTestId('offline-unavailable')).toBeVisible();

		offline = false;
		resetNetworkForTests(false);
		resetNetworkForTests(true);
		const { reportNetworkFailure, reportNetworkSuccess } =
			await import('#lib/offline/network.svelte.ts');
		reportNetworkFailure();
		reportNetworkSuccess();

		await expect
			.poll(() => page.getByTestId('list-total').query()?.textContent ?? '')
			.toMatch(/65 résultats/);
	});
});
