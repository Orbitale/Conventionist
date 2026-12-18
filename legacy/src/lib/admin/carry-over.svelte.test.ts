import type { CrudDefinition } from '@orbitale/svelte-admin';
import { render } from '@testing-library/svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api_call } from '#lib/api.ts';
import LayoutFormField from '#lib/components/admin/fields/LayoutFormField.svelte';
import {
	captureFormValues,
	carriedFormValues,
	clearCarriedFormValues,
	formPageKey
} from './carry-over.ts';
import { activitiesCrud } from './cruds/planning-cruds.ts';
import { venuesCrud } from './cruds/venues.ts';
import { LayoutField } from './fields.ts';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

const EN = { locale: 'en', isAdmin: true, isWeb: true };
const FR = { locale: 'fr', isAdmin: true, isWeb: true };

function operation(crud: CrudDefinition<unknown>, name: string) {
	const found = crud.options.operations.find((op) => op.name === name);
	if (!found) {
		throw new Error(`no operation ${name}`);
	}
	return found;
}

/** A form as rendered by SvelteAdmin, in its holder (the crud page's `formHolder`). */
function holder(html: string): HTMLElement {
	const element = document.createElement('div');
	element.innerHTML = `<form>${html}</form>`;
	document.body.append(element);
	return element;
}

/**
 * REVIEW-SVELTEADMIN SA-01 / QUIRKS-2 N-01: switching the language of a changed form keeps what
 * was typed. The dashboard of the other locale has other crud/operation objects whose New/Edit
 * operation loads the entity again: the typed values are carried to its state provider.
 */
describe('form values carried over a language switch (SA-01)', () => {
	beforeEach(() => {
		clearCarriedFormValues();
		vi.mocked(api_call).mockReset();
	});
	afterEach(() => {
		document.body.innerHTML = '';
	});

	it('gives the typed values of an edit form to the same page in the other locale', async () => {
		const venue = { id: 'v1', name: 'CPC', city: 'Le Puy', creator_ids: [] };
		vi.mocked(api_call).mockImplementation(async (command: string) =>
			command === 'get_venue' ? venue : { items: [], total: 0, page: 1, per_page: 20 }
		);
		const key = formPageKey('venues', 'edit', 'v1');
		captureFormValues(
			key,
			holder('<input name="name" value="Renamed venue"><input name="city" value="Lyon">'),
			operation(venuesCrud(EN), 'edit')
		);

		const fr = venuesCrud(FR);
		const loaded = (await fr.options.stateProvider.provide(operation(fr, 'edit'), {
			id: 'v1'
		})) as Record<string, unknown>;
		expect(loaded).toMatchObject({ id: 'v1', name: 'Renamed venue', city: 'Lyon' });
		expect(loaded.__carried).toEqual(expect.arrayContaining(['name', 'city']));

		// Another entity or the view page: the values stay where they belong.
		const other = (await fr.options.stateProvider.provide(operation(fr, 'edit'), {
			id: 'v2'
		})) as Record<string, unknown>;
		expect(other.name).toBe('CPC');
		const view = (await fr.options.stateProvider.provide(operation(fr, 'view'), {
			id: 'v1'
		})) as Record<string, unknown>;
		expect(view.name).toBe('CPC');
	});

	it('keeps the typed values of a new form, unchecked boxes included', async () => {
		const key = formPageKey('activities', 'new', undefined);
		captureFormValues(
			key,
			holder(
				'<input name="name" value="Jeu de rôle"><textarea name="description">Long</textarea>' +
					'<input type="checkbox" name="flag" value="1">'
			),
			operation(activitiesCrud(EN), 'new')
		);
		const fr = activitiesCrud(FR);
		expect(await fr.options.stateProvider.provide(operation(fr, 'new'), {})).toMatchObject({
			name: 'Jeu de rôle',
			description: 'Long',
			flag: false
		});
		clearCarriedFormValues(key);
		expect(carriedFormValues(key)).not.toBeNull();
		clearCarriedFormValues(formPageKey('activities', 'list', undefined));
		expect(carriedFormValues(key)).toBeNull();
	});

	it('submits a carried nested layout as an edit', () => {
		const field = new LayoutField('floors', 'labels.floors');
		const floors = [{ id: 'f1', name: 'RDC (renamed)', rooms: [] }];
		const { container } = render(LayoutFormField, {
			field,
			value: floors,
			data: { floors, __carried: ['floors'] }
		});
		const input = container.querySelector('input[name="floors"]') as HTMLInputElement;
		expect(JSON.parse(input.value)).toEqual(floors);
	});
});
