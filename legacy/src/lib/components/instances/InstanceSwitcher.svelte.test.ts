import { render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { invoke, isTauri } from '@tauri-apps/api/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api_call } from '#lib/api.ts';
import { LOCAL_ACTIVE, REMOTE_ACTIVE } from '#lib/components/testing/instances.ts';
import { instances, loadInstances, navigation } from '#lib/instances.svelte.ts';
import InstanceSiteNotice from './InstanceSiteNotice.svelte';
import InstanceSwitcher from './InstanceSwitcher.svelte';
import InstanceUnreachableAlert from './InstanceUnreachableAlert.svelte';

vi.mock('@tauri-apps/api/core', () => ({ invoke: vi.fn(), isTauri: vi.fn(() => true) }));

describe('instance switcher and notices (docs/INSTANCES.md §4, §5)', () => {
	beforeEach(() => {
		vi.mocked(isTauri).mockReturnValue(true);
	});

	afterEach(() => {
		instances.state = null;
		instances.unreachable = false;
	});

	it('switches to another instance, or opens the instances page', async () => {
		const user = userEvent.setup();
		const assign = vi.spyOn(navigation, 'assign').mockImplementation(() => undefined);
		vi.mocked(invoke).mockResolvedValueOnce(LOCAL_ACTIVE);
		await loadInstances(true);
		render(InstanceSwitcher);
		await user.click(screen.getByRole('button', { name: 'Instance : Conventionist' }));
		expect(screen.getByText('Conventionist', { selector: '.dropdown-item' })).toHaveAttribute(
			'aria-current',
			'true'
		);
		expect(screen.getByRole('link', { name: /Gérer les instances/ })).toHaveAttribute(
			'href',
			'/fr/instances'
		);
		vi.mocked(invoke).mockResolvedValueOnce(LOCAL_ACTIVE.instances[1]);
		await user.click(screen.getByRole('button', { name: 'Festival 2027' }));
		expect(invoke).toHaveBeenLastCalledWith('select_instance', { instanceId: 'i-remote' });
		expect(assign).toHaveBeenCalledWith('/');
	});

	it('offers the instances page when the remote instance cannot be reached', async () => {
		vi.mocked(invoke).mockResolvedValueOnce(REMOTE_ACTIVE);
		await loadInstances(true);
		render(InstanceUnreachableAlert);
		expect(screen.queryByRole('alert')).not.toBeInTheDocument();
		vi.mocked(invoke).mockRejectedValueOnce({
			code: 'network',
			message: 'errors.network',
			status: 0
		});
		await expect(api_call('list_events', {}, 'tauri')).rejects.toMatchObject({ code: 'network' });
		const alert = await screen.findByRole('alert');
		expect(alert).toHaveTextContent("Le serveur de l'instance « Festival 2027 » est injoignable.");
		expect(screen.getByRole('link', { name: 'Choisir une autre instance' })).toHaveAttribute(
			'href',
			'/fr/instances'
		);
	});

	it('shows the website address of an e-mail link page', () => {
		render(InstanceSiteNotice, { url: 'https://conv.example.org/verify-email' });
		expect(screen.getByRole('heading', { name: "Page du site de l'instance" })).toBeInTheDocument();
		expect(
			screen.getByRole('link', { name: 'https://conv.example.org/verify-email' })
		).toHaveAttribute('href', 'https://conv.example.org/verify-email');
	});
});
