import { ChoiceField, initLocale } from '@orbitale/svelte-admin';
import { render, screen, waitFor } from '@testing-library/svelte';
import { describe, expect, it, vi } from 'vitest';
import { DynamicField } from '#lib/admin/fields.ts';
import { adminTheme } from '#lib/admin/theme.ts';
import DynamicFormField from './DynamicFormField.svelte';

/**
 * REVIEW-SVELTEADMIN SA-02: the options of a `DynamicField` are derived once, then again only when
 * one of its `dependsOn` values changes. Typing in another field must not reload the choices.
 */
initLocale('fr');

describe('DynamicFormField (SA-02)', () => {
	function setup() {
		const load = vi.fn(async (eventId: string) => [
			{ value: `b-${eventId}`, label: `Booth of ${eventId}` }
		]);
		const field = new DynamicField(
			new ChoiceField('booth_id', 'labels.booth', { choices: [], placeholder: '' }),
			(data) => {
				const eventId = String(data.event_id ?? '');
				return { choices: () => load(eventId), disabled: !eventId };
			},
			{ dependsOn: ['event_id'] }
		);
		const props = $state({
			field,
			theme: adminTheme,
			value: '',
			data: { event_id: 'e1', name: '' } as Record<string, unknown>
		});
		render(DynamicFormField, props);
		return { load, props };
	}

	it('loads the choices once while the user types in other fields', async () => {
		const { load, props } = setup();
		await screen.findByRole('option', { name: 'Booth of e1' });
		for (const name of ['M', 'My', 'My ', 'My e', 'My ev', 'My eve', 'My even', 'My event']) {
			props.data = { ...props.data, name };
			await Promise.resolve();
		}
		await new Promise((resolve) => setTimeout(resolve, 20));
		expect(load).toHaveBeenCalledTimes(1);
	});

	it('reloads them when a field it depends on changes', async () => {
		const { load, props } = setup();
		await screen.findByRole('option', { name: 'Booth of e1' });
		props.data = { ...props.data, event_id: 'e2' };
		await screen.findByRole('option', { name: 'Booth of e2' });
		expect(load.mock.calls).toEqual([['e1'], ['e2']]);
		props.data = { ...props.data, event_id: '' };
		await waitFor(() => expect(screen.getByRole('combobox')).toBeDisabled());
	});
});
