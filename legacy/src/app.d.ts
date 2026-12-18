import type { Offcanvas, Tooltip } from 'bootstrap';
import type { CurrentUser } from '#lib/types.ts';

declare global {
	const __APP_TARGET__: 'tauri' | 'web' | 'demo';

	namespace App {
		interface Locals {
			/** Resolved from the session cookie (or bearer token) by `hooks.server.ts` (web target). */
			user: CurrentUser | null;
			/**
			 * Token of the session that resolved `user`: the session cookie, else the
			 * `Authorization: Bearer` token of the Tauri app (docs/INSTANCES.md §4); `null` without one.
			 */
			sessionToken: string | null;
		}
	}

	interface Window {
		bootstrap?: {
			Offcanvas: typeof Offcanvas;
			Tooltip: typeof Tooltip;
		};
	}
}

export {};
