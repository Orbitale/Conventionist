import { APP_TARGET, app_call, loadInstancesState, onRemoteNetworkError } from '#lib/api.ts';
import type { Instance, InstancePayload, InstancesState } from '#lib/types.ts';

/**
 * Instances of the Tauri app (docs/INSTANCES.md §5): the active one decides which backend the
 * commands go to (`api_call`) and whether the interface has accounts (`accountsEnabled`).
 * Loaded once at startup by the root `load` (`loadInstances`), before the pages run; the web and
 * demo builds have no instances.
 */
export const instances: {
	/** `list_instances`, `null` outside of the Tauri app (or before it is loaded). */
	state: InstancesState | null;
	loaded: boolean;
	/** The remote instance did not answer (`network` error): the layout offers the instances page. */
	unreachable: boolean;
} = $state({ state: null, loaded: false, unreachable: false });

/** The instances page and switcher only exist in the Tauri app. */
export function hasInstances(): boolean {
	return APP_TARGET === 'tauri';
}

/** The active instance, `null` when unknown (other builds, not loaded yet). */
export function currentInstance(): Instance | null {
	const state = instances.state;
	return state?.instances.find((instance) => instance.id === state.active_id) ?? null;
}

/**
 * The effective backend has user accounts (login, register, logout, users, back-office guard):
 * the web build, or the Tauri app on a remote instance. The local backends (Tauri local instance,
 * demo) have their built-in administrator instead, and can reset the demo data.
 */
export function accountsEnabled(): boolean {
	return APP_TARGET === 'web' || (APP_TARGET === 'tauri' && currentInstance()?.kind === 'remote');
}

/** (Re)loads the instances of the Tauri app; resolves at once in the other builds. */
export async function loadInstances(force = false): Promise<InstancesState | null> {
	if (APP_TARGET !== 'tauri') {
		instances.loaded = true;
		return null;
	}
	onRemoteNetworkError(reportUnreachable);
	const state = await loadInstancesState(force);
	instances.state = state;
	instances.loaded = true;
	return state;
}

function reportUnreachable(): void {
	instances.unreachable = true;
}

export async function addInstance(payload: InstancePayload): Promise<Instance> {
	const instance = await app_call<Instance>('add_instance', { payload });
	await loadInstances(true);
	return instance;
}

export async function updateInstance(id: string, payload: InstancePayload): Promise<Instance> {
	const instance = await app_call<Instance>('update_instance', { instanceId: id, payload });
	await loadInstances(true);
	return instance;
}

export async function removeInstance(id: string, deleteData: boolean): Promise<void> {
	await app_call<null>('remove_instance', { instanceId: id, deleteData });
	await loadInstances(true);
}

/** `select_instance`, then a full reload of the app on `/` (every store belongs to the old one). */
export async function selectInstance(id: string): Promise<void> {
	await app_call<Instance>('select_instance', { instanceId: id });
	navigation.assign('/');
}

/** Full page load (tests replace it: jsdom does not navigate). */
export const navigation = {
	assign: (url: string) => window.location.assign(url)
};
