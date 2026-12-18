import { api_call } from '#lib/api.ts';
import type { CurrentUser } from '#lib/types.ts';

/**
 * The current user (`current_user` command): the local administrator in the demo and on a local
 * instance of the Tauri app, the session's user (or `null`) on the web target and on a remote
 * instance (docs/INSTANCES.md §5).
 */
export const session: { user: CurrentUser | null; loaded: boolean } = $state({
	user: null,
	loaded: false
});

let loading: Promise<CurrentUser | null> | undefined;

export function loadSession(force = false): Promise<CurrentUser | null> {
	if (force || !loading) {
		loading = api_call<CurrentUser | null>('current_user')
			.then((user) => {
				session.user = user;
				return user;
			})
			.catch((error: unknown) => {
				loading = undefined;
				throw error;
			})
			.finally(() => {
				session.loaded = true;
			});
	}
	return loading;
}

/**
 * QUIRKS-2 Q-35 (web target): the user resolved by the server for this page (root `+layout.ts`),
 * so that the server-rendered navbar already has the account links and the browser does not ask
 * again. `undefined` = unknown (the layouts call `loadSession`). On the server the store is shared
 * by every request: the root layout seeds it synchronously before rendering, like the locale, and
 * an unknown user resets it (nothing leaks from the previous request).
 */
export function seedSession(user: CurrentUser | null | undefined): void {
	session.user = user ?? null;
	session.loaded = user !== undefined;
	if (typeof window !== 'undefined' && user !== undefined) {
		loading = Promise.resolve(user);
	}
}
