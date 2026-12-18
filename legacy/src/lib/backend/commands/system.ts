import type { CurrentUser } from '#lib/types.ts';
import type { Args } from '../args.ts';
import type { CommandContext } from '../context.ts';
import type { SqlDriver } from '../driver.ts';
import { resetToFixtures } from '../fixtures.ts';

/** The authenticated user, or `null` for anonymous visitors (local targets: the local admin). */
export async function currentUser(ctx: CommandContext): Promise<CurrentUser | null> {
	return ctx.user;
}

/**
 * Replaces the data with `database/fixtures/demo.json`. Local targets only (F-02): on the web it
 * would wipe production data and re-create the fixture accounts with known passwords, so the web
 * registry answers `unknown_command` (a web database is seeded once with `DATABASE_SEED=demo`).
 */
export async function resetDemoData(
	ctx: CommandContext,
	db: SqlDriver,
	_args: Args
): Promise<null> {
	await resetToFixtures(db, undefined, ctx.now());
	return null;
}

const LOCAL_TARGETS = ['tauri', 'demo'] as const;

export const systemCommands = {
	current_user: { access: 'public', handler: currentUser },
	reset_demo_data: { access: 'admin', handler: resetDemoData, targets: LOCAL_TARGETS }
} as const;
