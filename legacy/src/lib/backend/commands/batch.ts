import { Args } from '../args.ts';
import type { CommandContext } from '../context.ts';
import type { SqlDriver } from '../driver.ts';
import { invalidParams, toBackendError } from '../errors.ts';
import type { DeletableEntity, DeleteManyResult } from '#lib/types.ts';
import { DELETABLE_ENTITIES } from '#lib/types.ts';
import { deleteActivity } from './activities.ts';
import { deleteBooth } from './booths.ts';
import { deleteEvent } from './events.ts';
import { deleteFloor } from './floors.ts';
import type { CommandHandler } from './index.ts';
import { deleteRoom } from './rooms.ts';
import { deleteTimeSlot } from './time-slots.ts';
import { deleteVenue } from './venues.ts';

/** Most ids accepted by one `delete_many` call (the largest list page, `perPage` ≤ 100). */
export const DELETE_MANY_MAX_IDS = 100;

/** The single-delete command of each entity, and the name of its id parameter. */
const SINGLE_DELETES: Record<DeletableEntity, { handler: CommandHandler; idParam: string }> = {
	venue: { handler: deleteVenue, idParam: 'venueId' },
	floor: { handler: deleteFloor, idParam: 'floorId' },
	room: { handler: deleteRoom, idParam: 'roomId' },
	booth: { handler: deleteBooth, idParam: 'boothId' },
	event: { handler: deleteEvent, idParam: 'eventId' },
	time_slot: { handler: deleteTimeSlot, idParam: 'timeSlotId' },
	activity: { handler: deleteActivity, idParam: 'activityId' }
};

/**
 * ADM-023 (SPEC D-5): batch delete of the back-office lists (legacy EasyAdmin `batchDelete`).
 * Every id goes through the entity's single `delete_*` command, in its own transaction, so the
 * same permission (`*.delete`, admin only) and `conflict` (children, OQ-016) rules apply; a refused
 * item does not stop the others. Ids are de-duplicated, order kept.
 */
export async function deleteMany(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<DeleteManyResult> {
	const entity = args.oneOf('entity', DELETABLE_ENTITIES);
	const ids = Array.from(new Set(args.stringList('ids')));
	if (ids.length === 0 || ids.length > DELETE_MANY_MAX_IDS) {
		throw invalidParams(
			`Invalid argument \`ids\`: expected 1 to ${DELETE_MANY_MAX_IDS} identifiers`
		);
	}
	const { handler, idParam } = SINGLE_DELETES[entity];
	const result: DeleteManyResult = { deleted: [], refused: [] };
	for (const id of ids) {
		try {
			await db.transaction((tx) => handler(ctx, tx, new Args({ [idParam]: id })));
			result.deleted.push(id);
		} catch (error) {
			const backendError = toBackendError(error);
			if (backendError.code === 'internal') {
				console.error(`delete_many: deleting ${entity} ${id} failed`, error);
			}
			result.refused.push({
				id,
				code: backendError.code,
				message: backendError.message,
				blocking: backendError.blocking ?? []
			});
		}
	}
	return result;
}

export const batchCommands = {
	delete_many: { access: 'admin', handler: deleteMany }
} as const;
