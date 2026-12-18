import { render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { LayoutField } from '#lib/admin/fields.ts';
import { newKey, type FloorNode } from '#lib/admin/layout.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import LayoutFormField from './LayoutFormField.svelte';

vi.mock('#lib/confirm.svelte.ts', () => ({ confirm: vi.fn() }));

const LAYOUT = (): FloorNode[] => [
	{
		key: newKey(),
		id: 'f1',
		name: 'RDC',
		rooms: [
			{
				key: newKey(),
				id: 'r1',
				name: 'Hall principal',
				booths: [
					{
						key: newKey(),
						id: 'b1',
						name: 'Table 1',
						max_number_of_participants: 5,
						available_equipment: { table: 2 },
						allow_attendee_registration: true
					}
				]
			}
		]
	}
];

function submitted(container: HTMLElement): string {
	return (container.querySelector('input[type="hidden"][name="floors"]') as HTMLInputElement).value;
}

describe('LayoutFormField: nested venue layout (ADM-004, BR-039, OQ-016)', () => {
	const field = new LayoutField('floors', 'labels.floors');

	it('does not send the floors while the layout is unchanged', () => {
		const { container } = render(LayoutFormField, { field, value: LAYOUT() });
		expect(submitted(container)).toBe('');
		// The parsed value of an untouched field: absent from the payload.
		expect(field.parseSubmittedValue('')).toBeUndefined();
	});

	it('adds a room with a booth and removes a booth, then sends the full tree', async () => {
		const user = userEvent.setup();
		vi.mocked(confirm).mockResolvedValue(true);
		const onChange = vi.fn();
		const { container } = render(LayoutFormField, { field, value: LAYOUT(), onChange });

		await user.click(screen.getByRole('button', { name: 'Retirer le stand Table 1' }));
		expect(confirm).toHaveBeenCalled();
		await user.click(screen.getByRole('button', { name: /Ajouter une salle/ }));
		const roomNames = screen.getAllByRole('textbox', { name: /Nom de la salle/ });
		await user.type(roomNames[1], 'Scène');
		const addBooth = screen.getAllByRole('button', { name: /Ajouter un stand/ });
		await user.click(addBooth[1]);
		await user.type(screen.getByRole('textbox', { name: /Nom du stand/ }), 'Public');

		expect(onChange).toHaveBeenCalled();
		expect(field.parseSubmittedValue(submitted(container))).toEqual([
			{
				id: 'f1',
				name: 'RDC',
				rooms: [
					{ id: 'r1', name: 'Hall principal', booths: [] },
					{
						id: null,
						name: 'Scène',
						booths: [
							{
								id: null,
								name: 'Public',
								max_number_of_participants: null,
								available_equipment: {},
								allow_attendee_registration: true
							}
						]
					}
				]
			}
		]);
	});

	it('shows nested violations on their field', async () => {
		render(LayoutFormField, {
			field,
			value: LAYOUT(),
			errors: [
				{
					field: 'floors',
					message: 'validators.name_blank',
					params: { path: 'floors.0.rooms.0.booths.0.name' }
				}
			]
		});
		expect(
			await screen.findByRole('textbox', {
				name: /Nom du stand/,
				description: 'Veuillez entrer un nom'
			})
		).toHaveClass('is-invalid');
	});
});
