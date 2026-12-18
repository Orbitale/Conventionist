import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { invoke, isTauri } from '@tauri-apps/api/core';
import { invoke as invokeBrowser } from '#lib/backend/browser/index.ts';
import { BackendError, validationFailed } from '#lib/backend/errors.ts';

vi.mock('@tauri-apps/api/core', () => ({
	invoke: vi.fn(),
	isTauri: vi.fn()
}));

vi.mock('#lib/backend/browser/index.ts', () => ({
	invoke: vi.fn()
}));

import {
	activeInstance,
	api_call,
	app_call,
	ApiError,
	loadInstancesState,
	onRemoteNetworkError
} from './api.ts';
import type { InstancesState } from './types.ts';

const LOCAL: InstancesState = {
	active_id: 'i-local',
	instances: [
		{
			id: 'i-local',
			name: 'Conventionist',
			kind: 'local',
			url: null,
			created_at: '2026-01-01 10:00:00',
			logged_in: false
		},
		{
			id: 'i-remote',
			name: 'Festival',
			kind: 'remote',
			url: 'https://conv.example.org',
			created_at: '2026-01-02 10:00:00',
			logged_in: true
		}
	]
};
const REMOTE: InstancesState = { ...LOCAL, active_id: 'i-remote' };

/** Loads the instances of the app (`list_instances`), then forgets that call. */
async function useInstances(state: InstancesState | Error) {
	if (state instanceof Error) {
		vi.mocked(invoke).mockRejectedValueOnce(state);
	} else {
		vi.mocked(invoke).mockResolvedValueOnce(state);
	}
	await loadInstancesState(true);
	vi.mocked(invoke).mockClear();
}

describe('api_call', () => {
	beforeEach(() => {
		vi.mocked(invoke).mockReset();
		vi.mocked(isTauri).mockReset().mockReturnValue(true);
		vi.mocked(invokeBrowser).mockReset();
	});

	afterEach(() => {
		vi.unstubAllGlobals();
	});

	describe('tauri', () => {
		beforeEach(() => useInstances(LOCAL));

		it('forwards commands to invoke', async () => {
			vi.mocked(invoke).mockResolvedValueOnce([{ id: 'v1' }]);
			await expect(api_call('list_venues', { page: 1 }, 'tauri')).resolves.toEqual([{ id: 'v1' }]);
			expect(invoke).toHaveBeenCalledWith('list_venues', { page: 1 });
		});

		it('turns Rust rejections into ApiErrors', async () => {
			vi.mocked(invoke).mockRejectedValueOnce({
				code: 'validation_failed',
				message: 'errors.validation_failed',
				violations: [{ field: 'name', message: 'validators.name_blank' }]
			});
			const error = await api_call('create_venue', {}, 'tauri').catch((e: unknown) => e);
			expect(error).toBeInstanceOf(ApiError);
			expect(error).toMatchObject({ code: 'validation_failed', status: 422 });
			expect((error as ApiError).fieldErrors()).toEqual({
				name: [{ field: 'name', message: 'validators.name_blank' }]
			});
		});

		it('turns Tauri argument errors (plain strings) into invalid_params', async () => {
			vi.mocked(invoke).mockRejectedValueOnce(
				'invalid args `venueId` for command `get_venue`: invalid type: integer `1`, expected a string'
			);
			const error = await api_call('get_venue', { venueId: 1 }, 'tauri').catch((e: unknown) => e);
			expect(error).toBeInstanceOf(ApiError);
			expect(error).toMatchObject({ code: 'invalid_params', status: 400 });
			expect((error as ApiError).message).toMatch(/^invalid args `venueId`/);
		});

		it('rejects the tauri target outside of the Tauri app', async () => {
			vi.mocked(isTauri).mockReturnValue(false);
			await expect(api_call('list_venues', {}, 'tauri')).rejects.toThrow('errors.wrong_backend');
			expect(invoke).not.toHaveBeenCalled();
		});

		it('loads the instances once, and falls back to the local backend when it cannot', async () => {
			await useInstances(new Error('unknown command list_instances'));
			expect(await activeInstance()).toBeNull();
			vi.mocked(invoke).mockResolvedValueOnce([]);
			await expect(api_call('list_venues', {}, 'tauri')).resolves.toEqual([]);
			expect(invoke).toHaveBeenCalledTimes(1);
			expect(invoke).toHaveBeenCalledWith('list_venues', {});
		});
	});

	describe('tauri, remote instance (docs/INSTANCES.md §3, §5)', () => {
		beforeEach(() => useInstances(REMOTE));
		afterEach(() => onRemoteNetworkError(null));

		it('sends the commands through remote_call', async () => {
			expect(await activeInstance()).toMatchObject({ id: 'i-remote', kind: 'remote' });
			vi.mocked(invoke).mockResolvedValueOnce({ id: 'v1' });
			await expect(api_call('get_venue', { venueId: 'v1' }, 'tauri')).resolves.toEqual({
				id: 'v1'
			});
			expect(invoke).toHaveBeenCalledTimes(1);
			expect(invoke).toHaveBeenCalledWith('remote_call', {
				command: 'get_venue',
				params: { venueId: 'v1' }
			});
		});

		it('keeps the HTTP status, violations and blockers of the server errors', async () => {
			vi.mocked(invoke).mockRejectedValueOnce({
				code: 'validation_failed',
				message: 'errors.validation_failed',
				violations: [{ field: 'name', message: 'validators.name_blank' }],
				status: 422
			});
			const error = await api_call('create_venue', {}, 'tauri').catch((e: unknown) => e);
			expect(error).toBeInstanceOf(ApiError);
			expect(error).toMatchObject({ code: 'validation_failed', status: 422 });
			expect((error as ApiError).fieldErrors()).toEqual({
				name: [{ field: 'name', message: 'validators.name_blank' }]
			});
			vi.mocked(invoke).mockRejectedValueOnce({
				code: 'conflict',
				message: 'errors.delete_has_dependents',
				blocking: [{ kind: 'floor', count: 2, names: ['A'] }],
				status: 409
			});
			await expect(api_call('delete_venue', {}, 'tauri')).rejects.toMatchObject({
				code: 'conflict',
				status: 409,
				blocking: [{ kind: 'floor', count: 2, names: ['A'] }]
			});
			vi.mocked(invoke).mockRejectedValueOnce({
				code: 'unauthenticated',
				message: 'errors.unauthenticated',
				status: 401
			});
			await expect(api_call('list_users', {}, 'tauri')).rejects.toMatchObject({
				code: 'unauthenticated',
				status: 401
			});
		});

		it('reports an unreachable server as a network error with status 0', async () => {
			const listener = vi.fn();
			onRemoteNetworkError(listener);
			vi.mocked(invoke).mockRejectedValueOnce({
				code: 'network',
				message: 'errors.network',
				status: 0
			});
			const error = await api_call('list_events', {}, 'tauri').catch((e: unknown) => e);
			expect(error).toMatchObject({ code: 'network', message: 'errors.network', status: 0 });
			expect(listener).toHaveBeenCalledWith(error);
			vi.mocked(invoke).mockRejectedValueOnce({
				code: 'payload_too_large',
				message: 'errors.payload_too_large',
				status: 413
			});
			await expect(api_call('update_venue', {}, 'tauri')).rejects.toMatchObject({
				code: 'payload_too_large',
				status: 413
			});
			expect(listener).toHaveBeenCalledTimes(1);
		});
	});

	describe('app commands', () => {
		it('always run in the app, whatever the active instance', async () => {
			await useInstances(REMOTE);
			vi.mocked(invoke).mockResolvedValueOnce(LOCAL);
			await expect(app_call('list_instances')).resolves.toEqual(LOCAL);
			expect(invoke).toHaveBeenCalledWith('list_instances', {});
		});

		it('turn rejections into ApiErrors, and need the Tauri app', async () => {
			vi.mocked(invoke).mockRejectedValueOnce({
				code: 'conflict',
				message: 'errors.instance_active'
			});
			await expect(app_call('remove_instance', { instanceId: 'x' })).rejects.toMatchObject({
				code: 'conflict',
				message: 'errors.instance_active',
				status: 409
			});
			vi.mocked(isTauri).mockReturnValue(false);
			await expect(app_call('list_instances')).rejects.toThrow('errors.wrong_backend');
		});
	});

	describe('demo', () => {
		it('forwards commands to the browser backend', async () => {
			vi.mocked(invokeBrowser).mockResolvedValueOnce({ id: 'v1' });
			await expect(api_call('get_venue', { venueId: 'v1' }, 'demo')).resolves.toEqual({ id: 'v1' });
			expect(invokeBrowser).toHaveBeenCalledWith('get_venue', { venueId: 'v1' });
			expect(invoke).not.toHaveBeenCalled();
		});

		it('turns BackendErrors into ApiErrors', async () => {
			vi.mocked(invokeBrowser).mockRejectedValueOnce(
				validationFailed([{ field: 'name', message: 'x' }])
			);
			await expect(api_call('create_venue', {}, 'demo')).rejects.toMatchObject({
				name: 'ApiError',
				code: 'validation_failed',
				status: 422,
				violations: [{ field: 'name', message: 'x' }]
			});
			vi.mocked(invokeBrowser).mockRejectedValueOnce(new BackendError('not_found'));
			await expect(api_call('get_venue', {}, 'demo')).rejects.toMatchObject({
				code: 'not_found',
				status: 404
			});
		});
	});

	describe('web', () => {
		it('posts JSON to the command endpoint', async () => {
			const fetchMock = vi
				.fn()
				.mockResolvedValue(new Response(JSON.stringify({ id: 'v1' }), { status: 200 }));
			vi.stubGlobal('fetch', fetchMock);
			await expect(api_call('get_venue', { venueId: 'v1' }, 'web')).resolves.toEqual({ id: 'v1' });
			expect(fetchMock).toHaveBeenCalledWith('/api/commands/get_venue', {
				method: 'POST',
				credentials: 'include',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
				body: '{"venueId":"v1"}'
			});
		});

		it('turns error bodies into ApiErrors with the HTTP status', async () => {
			vi.stubGlobal(
				'fetch',
				vi.fn().mockResolvedValue(
					new Response(
						JSON.stringify({ error: { code: 'forbidden', message: 'errors.forbidden' } }),
						{
							status: 403
						}
					)
				)
			);
			await expect(api_call('delete_venue', {}, 'web')).rejects.toMatchObject({
				code: 'forbidden',
				message: 'errors.forbidden',
				status: 403
			});
		});

		it('reports unexpected responses and network failures', async () => {
			vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('<html>', { status: 502 })));
			await expect(api_call('list_venues', {}, 'web')).rejects.toMatchObject({
				code: 'internal',
				status: 502
			});
			vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')));
			await expect(api_call('list_venues', {}, 'web')).rejects.toMatchObject({
				code: 'network',
				status: 0
			});
		});
	});
});
