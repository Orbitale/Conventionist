import { render, screen, waitFor, within } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { invoke, isTauri } from '@tauri-apps/api/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LOCAL_ACTIVE } from '#lib/components/testing/instances.ts';
import { instances, loadInstances, navigation } from '#lib/instances.svelte.ts';
import { toasts } from '#lib/toast.svelte.ts';
import type { InstancesState } from '#lib/types.ts';
import InstancesPage from './InstancesPage.svelte';

vi.mock('@tauri-apps/api/core', () => ({ invoke: vi.fn(), isTauri: vi.fn(() => true) }));

/** The app commands of docs/INSTANCES.md §2, answered by `handlers` (by command name). */
let state: InstancesState;
let handlers: Record<string, (params: Record<string, unknown>) => unknown>;

async function renderPage() {
	await loadInstances(true);
	render(InstancesPage);
}

function item(name: string): HTMLElement {
	return screen.getByText(name).closest('li') as HTMLElement;
}

describe('InstancesPage (docs/INSTANCES.md §5)', () => {
	beforeEach(() => {
		state = structuredClone(LOCAL_ACTIVE);
		handlers = { list_instances: () => state };
		vi.mocked(isTauri).mockReturnValue(true);
		vi.mocked(invoke).mockImplementation(async (command, params) => {
			const handler = handlers[command];
			if (!handler) {
				throw { code: 'internal', message: `unexpected ${command}` };
			}
			return handler((params ?? {}) as Record<string, unknown>);
		});
		toasts.splice(0);
	});

	afterEach(() => {
		instances.state = null;
	});

	it('lists the instances, marks the active one, which cannot be deleted', async () => {
		await renderPage();
		const list = screen.getByRole('list', { name: "Instances de l'application" });
		expect(within(list).getAllByRole('listitem')).toHaveLength(3);
		const active = item('Conventionist');
		expect(active).toHaveAttribute('aria-current', 'true');
		expect(within(active).getByText('Active')).toBeInTheDocument();
		expect(within(active).queryByRole('button', { name: /Utiliser/ })).not.toBeInTheDocument();
		expect(
			within(active).getByRole('button', { name: 'Supprimer « Conventionist »' })
		).toBeDisabled();
		const remote = item('Festival 2027');
		expect(
			within(remote).getByText(/Distante \(serveur\) · https:\/\/conv\.example\.org/)
		).toBeInTheDocument();
		expect(within(remote).getByText('Connecté')).toBeInTheDocument();
	});

	it('adds a remote instance and reloads the list', async () => {
		const user = userEvent.setup();
		handlers.add_instance = ({ payload }) => {
			const instance = {
				id: 'i-new',
				...(payload as { name: string; kind: 'remote'; url: string }),
				created_at: '2026-02-01 10:00:00',
				logged_in: false
			};
			state = { ...state, instances: [...state.instances, instance] };
			return instance;
		};
		await renderPage();
		await user.click(screen.getByRole('button', { name: /Ajouter une instance/ }));
		const dialog = screen.getByRole('dialog', { name: 'Nouvelle instance' });
		expect(within(dialog).getByLabelText(/Mode d'exécution/)).toHaveValue('remote');
		await user.type(within(dialog).getByLabelText(/Nom/), 'Salon');
		await user.type(
			within(dialog).getByLabelText(/Adresse du serveur/),
			'https://salon.example.org'
		);
		await user.click(within(dialog).getByRole('button', { name: /Enregistrer/ }));
		expect(invoke).toHaveBeenCalledWith('add_instance', {
			payload: { name: 'Salon', kind: 'remote', url: 'https://salon.example.org' }
		});
		await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
		expect(item('Salon')).toBeInTheDocument();
		expect(toasts.map((toast) => toast.message)).toContain("L'instance « Salon » a été ajoutée.");
	});

	it('adds a local instance without URL', async () => {
		const user = userEvent.setup();
		handlers.add_instance = ({ payload }) => ({ id: 'i-new', ...(payload as object) });
		await renderPage();
		await user.click(screen.getByRole('button', { name: /Ajouter une instance/ }));
		const dialog = screen.getByRole('dialog');
		await user.selectOptions(within(dialog).getByLabelText(/Mode d'exécution/), 'local');
		expect(within(dialog).queryByLabelText(/Adresse du serveur/)).not.toBeInTheDocument();
		await user.type(within(dialog).getByLabelText(/Nom/), 'Test');
		await user.click(within(dialog).getByRole('button', { name: /Enregistrer/ }));
		expect(invoke).toHaveBeenCalledWith('add_instance', {
			payload: { name: 'Test', kind: 'local', url: null }
		});
	});

	it('shows the violations under the fields', async () => {
		const user = userEvent.setup();
		handlers.add_instance = () => {
			throw {
				code: 'validation_failed',
				message: 'errors.validation_failed',
				violations: [
					{ field: 'name', message: 'validators.instance_name_taken' },
					{ field: 'url', message: 'validators.url_invalid' }
				]
			};
		};
		await renderPage();
		await user.click(screen.getByRole('button', { name: /Ajouter une instance/ }));
		const dialog = screen.getByRole('dialog');
		await user.type(within(dialog).getByLabelText(/Nom/), 'Conventionist');
		await user.type(within(dialog).getByLabelText(/Adresse du serveur/), 'ftp://x');
		await user.click(within(dialog).getByRole('button', { name: /Enregistrer/ }));
		expect(
			await within(dialog).findByText('Une autre instance porte déjà ce nom.')
		).toBeInTheDocument();
		expect(within(dialog).getByLabelText(/Nom/)).toHaveClass('is-invalid');
		expect(within(dialog).getByLabelText(/Adresse du serveur/)).toHaveClass('is-invalid');
		expect(within(dialog).queryByRole('alert')).not.toBeInTheDocument();
	});

	it('edits an instance; its mode cannot change', async () => {
		const user = userEvent.setup();
		handlers.update_instance = ({ instanceId, payload }) => ({
			...state.instances.find((instance) => instance.id === instanceId),
			...(payload as object)
		});
		await renderPage();
		await user.click(screen.getByRole('button', { name: 'Modifier « Festival 2027 »' }));
		const dialog = screen.getByRole('dialog', { name: "Modifier l'instance « Festival 2027 »" });
		expect(within(dialog).getByLabelText(/Mode d'exécution/)).toBeDisabled();
		const name = within(dialog).getByLabelText(/Nom/);
		await user.clear(name);
		await user.type(name, 'Festival 2028');
		await user.click(within(dialog).getByRole('button', { name: /Enregistrer/ }));
		expect(invoke).toHaveBeenCalledWith('update_instance', {
			instanceId: 'i-remote',
			payload: { name: 'Festival 2028', kind: 'remote', url: 'https://conv.example.org' }
		});
		await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
	});

	it('deletes a local instance, with its data on request', async () => {
		const user = userEvent.setup();
		handlers.remove_instance = ({ instanceId }) => {
			state = {
				...state,
				instances: state.instances.filter((instance) => instance.id !== instanceId)
			};
			return null;
		};
		await renderPage();
		await user.click(screen.getByRole('button', { name: 'Supprimer « Brouillon »' }));
		const dialog = screen.getByRole('dialog', { name: "Supprimer l'instance « Brouillon »" });
		// Q-20: the focus is on Cancel.
		expect(within(dialog).getByRole('button', { name: 'Annuler' })).toHaveFocus();
		await user.click(within(dialog).getByLabelText(/Supprimer aussi les données locales/));
		await user.click(within(dialog).getByRole('button', { name: /^Supprimer$/ }));
		expect(invoke).toHaveBeenCalledWith('remove_instance', {
			instanceId: 'i-other',
			deleteData: true
		});
		await waitFor(() => expect(screen.queryByText('Brouillon')).not.toBeInTheDocument());
	});

	it('deletes a remote instance without data option, and shows refusals', async () => {
		const user = userEvent.setup();
		handlers.remove_instance = () => {
			throw { code: 'conflict', message: 'errors.instance_active' };
		};
		await renderPage();
		await user.click(screen.getByRole('button', { name: 'Supprimer « Festival 2027 »' }));
		const dialog = screen.getByRole('dialog');
		expect(within(dialog).queryByRole('checkbox')).not.toBeInTheDocument();
		await user.click(within(dialog).getByRole('button', { name: /^Supprimer$/ }));
		expect(invoke).toHaveBeenCalledWith('remove_instance', {
			instanceId: 'i-remote',
			deleteData: false
		});
		expect(await within(dialog).findByRole('alert')).toHaveTextContent(
			"L'instance active ne peut pas être supprimée"
		);
	});

	it('uses an instance: selects it then reloads the app on /', async () => {
		const user = userEvent.setup();
		const assign = vi.spyOn(navigation, 'assign').mockImplementation(() => undefined);
		handlers.select_instance = ({ instanceId }) =>
			state.instances.find((instance) => instance.id === instanceId);
		await renderPage();
		await user.click(screen.getByRole('button', { name: 'Utiliser « Festival 2027 »' }));
		expect(invoke).toHaveBeenCalledWith('select_instance', { instanceId: 'i-remote' });
		expect(assign).toHaveBeenCalledWith('/');
	});
});
