import { error } from '@sveltejs/kit';
import { browser } from '$app/env';
import { APP_TARGET } from '#lib/api.ts';
import { accountsEnabled, currentInstance, loadInstances } from '#lib/instances.svelte.ts';

/**
 * Account pages (login, register, password request) exist where the effective backend has
 * accounts (AUTH-013, D-4, docs/INSTANCES.md §5): the web build, or the Tauri app on a remote
 * instance — decided in the browser, these pages are never prerendered. 404 elsewhere.
 */
export async function accountsOnly(): Promise<void> {
	if (APP_TARGET === 'tauri' && browser) {
		await loadInstances();
	}
	if (!accountsEnabled()) {
		error(404, 'Not found');
	}
}

/**
 * Pages of the links sent by e-mail (e-mail verification, password reset): web pages, since they
 * rely on the cookies of the browser (reset session). The Tauri app on a remote instance shows the
 * address of that page on the instance's website instead (docs/INSTANCES.md §4): resolves to that
 * URL; `null` on the web build; 404 elsewhere.
 */
export async function emailLinkSite(path: string): Promise<string | null> {
	await accountsOnly();
	if (APP_TARGET === 'web') {
		return null;
	}
	return `${currentInstance()?.url ?? ''}${path}`;
}
