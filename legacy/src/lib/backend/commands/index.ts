import { Args } from '../args.ts';
import type { AppMode, CommandContext } from '../context.ts';
import type { SqlDriver } from '../driver.ts';
import { BackendError, forbidden, toBackendError, unauthenticated } from '../errors.ts';
import { isAdmin } from '../permissions.ts';
import { activityCommands } from './activities.ts';
import { attendeeCommands } from './attendees.ts';
import { batchCommands } from './batch.ts';
import { boothCommands } from './booths.ts';
import { calendarCommands } from './calendar.ts';
import { dashboardCommands } from './dashboard.ts';
import { eventCommands } from './events.ts';
import { floorCommands } from './floors.ts';
import { optionCommands } from './options.ts';
import { publicCommands } from './public.ts';
import { roomCommands } from './rooms.ts';
import { scheduledActivityCommands } from './scheduled-activities.ts';
import { systemCommands } from './system.ts';
import { timeSlotCommands } from './time-slots.ts';
import { venueCommands } from './venues.ts';
import { volunteerAssignmentCommands } from './volunteer-assignments.ts';
import { volunteerPostCommands } from './volunteer-posts.ts';
import { volunteerPublicCommands } from './volunteer-public.ts';
import { volunteerShiftCommands } from './volunteer-shifts.ts';
import { volunteerTeamCommands } from './volunteer-teams.ts';
import { volunteeringCommands } from './volunteering.ts';
import { volunteerCommands } from './volunteers.ts';

/**
 * Registry of the TS command implementations, shared by the demo backend (`browser/invoke.ts`)
 * and the web HTTP API (`src/routes/api/commands/[command]/+server.ts`). The Rust backend
 * registers the same names in `src-tauri/src/lib.rs`. Contract: `docs/COMMANDS.md`.
 *
 * `access` is a coarse gate checked before the handler runs; fine-grained rules (ownership) are
 * checked by the handlers with `permissions.ts`:
 * - `public`: anybody, including anonymous web visitors;
 * - `user`: an authenticated user (`unauthenticated` otherwise);
 * - `admin`: `ROLE_ADMIN` (`forbidden` otherwise).
 * `targets` restricts a command to some app modes (e.g. auth commands are web-only); other modes
 * answer `unknown_command`, like a Rust build that does not register them.
 */
export type Access = 'public' | 'user' | 'admin';

export type CommandHandler = (ctx: CommandContext, db: SqlDriver, args: Args) => Promise<unknown>;

export interface CommandDefinition {
	access: Access;
	handler: CommandHandler;
	targets?: readonly AppMode[];
}

export type CommandRegistry = Record<string, CommandDefinition>;

/**
 * Commands available in every target. Web-only commands that need Node (password hashing,
 * e-mails: auth and users) live in `src/lib/server/commands/` and are merged by the web endpoint
 * (`serverCommands`), so that they never end up in the browser bundle.
 */
export const commands: CommandRegistry = {
	...systemCommands,
	...venueCommands,
	...floorCommands,
	...roomCommands,
	...boothCommands,
	...optionCommands,
	...eventCommands,
	...timeSlotCommands,
	...activityCommands,
	...scheduledActivityCommands,
	...attendeeCommands,
	...calendarCommands,
	...dashboardCommands,
	...publicCommands,
	...batchCommands,
	// Volunteer management (docs/VOLUNTEERS.md, COMMANDS.md §12).
	...volunteerTeamCommands,
	...volunteerPostCommands,
	...volunteerShiftCommands,
	...volunteerCommands,
	...volunteerAssignmentCommands,
	...volunteeringCommands,
	...volunteerPublicCommands
};

export function hasCommand(
	name: string,
	mode: AppMode,
	registry: CommandRegistry = commands
): boolean {
	const definition = Object.hasOwn(registry, name) ? registry[name] : undefined;
	return !!definition && (!definition.targets || definition.targets.includes(mode));
}

/**
 * Runs a command: lookup, access gate, parameter parsing, handler. Every failure is a
 * `BackendError` (unexpected ones become `internal` and are logged, never leaked).
 */
export async function executeCommand(
	name: string,
	params: unknown,
	ctx: CommandContext,
	db: SqlDriver,
	registry: CommandRegistry = commands
): Promise<unknown> {
	if (!hasCommand(name, ctx.mode, registry)) {
		throw new BackendError('unknown_command', `Command ${name} not found`);
	}
	const definition = registry[name];
	try {
		if (definition.access !== 'public' && !ctx.user) {
			throw unauthenticated();
		}
		if (definition.access === 'admin' && !isAdmin(ctx.user)) {
			throw forbidden();
		}
		const args = new Args((params ?? {}) as Record<string, unknown>);
		const result = await definition.handler(ctx, db, args);
		return result === undefined ? null : result;
	} catch (error) {
		const backendError = toBackendError(error);
		if (backendError.code === 'internal') {
			console.error(`Command ${name} failed`, error);
		}
		throw backendError;
	}
}
