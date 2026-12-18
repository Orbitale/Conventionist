import { invoke, isTauri } from '@tauri-apps/api/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LOCAL_ACTIVE, REMOTE_ACTIVE } from '#lib/components/testing/instances.ts';
import { accountsOnly, emailLinkSite } from '#lib/components/auth/guard.ts';
import { canResetDemoData } from '#lib/stores/demo-data.svelte.ts';
import { accountsEnabled, currentInstance, instances, loadInstances } from './instances.svelte.ts';

const target = vi.hoisted(() => ({ value: 'tauri' }));

vi.mock('@tauri-apps/api/core', () => ({ invoke: vi.fn(), isTauri: vi.fn(() => true) }));
vi.mock('$app/env', () => ({ browser: true, building: false }));
vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	get APP_TARGET() {
		return target.value;
	}
}));

describe('instances (docs/INSTANCES.md §5)', () => {
	beforeEach(() => {
		target.value = 'tauri';
		vi.mocked(isTauri).mockReturnValue(true);
	});

	afterEach(() => {
		instances.state = null;
	});

	it('loads the active instance of the app', async () => {
		vi.mocked(invoke).mockResolvedValueOnce(REMOTE_ACTIVE);
		await expect(loadInstances(true)).resolves.toEqual(REMOTE_ACTIVE);
		expect(invoke).toHaveBeenCalledWith('list_instances');
		expect(instances.loaded).toBe(true);
		expect(currentInstance()).toMatchObject({ id: 'i-remote', name: 'Festival 2027' });
	});

	it('has accounts on the web build and on a remote instance only', async () => {
		vi.mocked(invoke).mockResolvedValueOnce(LOCAL_ACTIVE);
		await loadInstances(true);
		expect(accountsEnabled()).toBe(false);
		expect(canResetDemoData()).toBe(true);
		await expect(accountsOnly()).rejects.toMatchObject({ status: 404 });

		vi.mocked(invoke).mockResolvedValueOnce(REMOTE_ACTIVE);
		await loadInstances(true);
		expect(accountsEnabled()).toBe(true);
		expect(canResetDemoData()).toBe(false);
		await expect(accountsOnly()).resolves.toBeUndefined();

		target.value = 'demo';
		expect(accountsEnabled()).toBe(false);
		target.value = 'web';
		expect(accountsEnabled()).toBe(true);
		expect(canResetDemoData()).toBe(false);
	});

	it('sends the e-mail link pages to the website of a remote instance', async () => {
		vi.mocked(invoke).mockResolvedValueOnce(REMOTE_ACTIVE);
		await loadInstances(true);
		await expect(emailLinkSite('/verify-email')).resolves.toBe(
			'https://conv.example.org/verify-email'
		);
		vi.mocked(invoke).mockResolvedValueOnce(LOCAL_ACTIVE);
		await loadInstances(true);
		await expect(emailLinkSite('/verify-email')).rejects.toMatchObject({ status: 404 });
		target.value = 'web';
		await expect(emailLinkSite('/verify-email')).resolves.toBeNull();
		target.value = 'demo';
		await expect(emailLinkSite('/verify-email')).rejects.toMatchObject({ status: 404 });
	});

	it('does not ask the app outside of the Tauri build', async () => {
		target.value = 'web';
		await expect(loadInstances(true)).resolves.toBeNull();
		expect(invoke).not.toHaveBeenCalled();
	});
});
