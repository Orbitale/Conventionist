import { get } from 'svelte/store';
import { api_call, APP_TARGET } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { errorMessage } from '#lib/errors.ts';
import { accountsEnabled } from '#lib/instances.svelte.ts';
import { t } from '#lib/i18n/index.ts';
import { toast } from '#lib/toast.svelte.ts';

/**
 * Bumped when the data changed under every page at once (demo data reset): the root layout
 * re-creates the page, which reloads its data.
 */
export const dataVersion = $state({ value: 0 });

/**
 * `reset_demo_data` only exists in the local backends (COMMANDS.md §2): the demo, and the Tauri
 * app on a local instance (not on a remote one, docs/INSTANCES.md §5).
 */
export function canResetDemoData(): boolean {
	return !accountsEnabled();
}

/**
 * Q-31: "Reset demo data" (demo banner, dashboard of the local targets), after confirmation.
 * Resolves to `true` when the data was reset.
 */
export async function resetDemoData(): Promise<boolean> {
	const translate = get(t);
	const message = translate(
		APP_TARGET === 'demo' ? 'demo.reset.confirm' : 'demo.reset.confirm_local'
	);
	if (
		!canResetDemoData() ||
		!(await confirm(message, { variant: 'danger', confirmLabel: translate('demo.reset.button') }))
	) {
		return false;
	}
	try {
		await api_call('reset_demo_data');
		dataVersion.value++;
		toast(translate('demo.reset.done'));
		return true;
	} catch (error) {
		toast(errorMessage(error, translate), 'danger');
		return false;
	}
}
