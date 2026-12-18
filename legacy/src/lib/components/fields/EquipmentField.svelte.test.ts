import { render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import type { Equipment } from '#lib/types.ts';
import EquipmentField from './EquipmentField.svelte';

// The booth editor of the nested venue layout (ADM-008, ADM-022). The standalone forms (booth,
// activity, time slot) use SvelteAdmin's KeyValueObjectField (`EquipmentField` of
// `src/lib/admin/cruds/common.ts`).
describe('EquipmentField (ADM-022)', () => {
	it('edits the equipment as name/quantity rows', async () => {
		const user = userEvent.setup();
		const props = $state({ id: 'eq', label: 'Matériel disponible', value: {} as Equipment });
		render(EquipmentField, props);

		await user.click(screen.getByRole('button', { name: /Ajouter du matériel/ }));
		await user.type(screen.getByRole('textbox', { name: 'Matériel 1' }), 'chaises');
		await user.clear(screen.getByRole('spinbutton', { name: 'Quantité 1' }));
		await user.type(screen.getByRole('spinbutton', { name: 'Quantité 1' }), '6');
		await user.click(screen.getByRole('button', { name: /Ajouter du matériel/ }));
		await user.type(screen.getByRole('textbox', { name: 'Matériel 2' }), 'table');
		expect(props.value).toEqual({ chaises: 6, table: 1 });

		await user.click(screen.getByRole('button', { name: 'Supprimer chaises' }));
		expect(props.value).toEqual({ table: 1 });
	});
});
