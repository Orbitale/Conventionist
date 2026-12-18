/**
 * Backoffice dashboard (ADM-002). OQ-028: every user gets the same cards (the legacy non-admin
 * dashboard was blank); counters are scoped to what the user owns (admins: everything).
 */
import type { DashboardData, ScheduledActivityState } from '#lib/types.ts';
import { SCHEDULED_ACTIVITY_STATES } from '#lib/types.ts';
import { ownedBy } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { SqlDriver, SqlValue } from '../driver.ts';
import { isAdmin, requireUser } from '../permissions.ts';
import { upcomingThreshold } from './events.ts';

export async function getDashboard(ctx: CommandContext, db: SqlDriver): Promise<DashboardData> {
	const user = requireUser(ctx);
	const admin = isAdmin(user);
	const count = async (sql: string, scope: string, params: SqlValue[] = []) => {
		const row = await db.get<{ n: number }>(
			admin ? sql.replace('%SCOPE%', '1 = 1') : sql.replace('%SCOPE%', scope),
			admin ? params : [...params, user.id]
		);
		return Number(row?.n ?? 0);
	};
	const eventScope = ownedBy('event_creators', 'e.id');
	const states = Object.fromEntries(SCHEDULED_ACTIVITY_STATES.map((s) => [s, 0])) as Record<
		ScheduledActivityState,
		number
	>;
	const scheduleRows = await db.query(
		`SELECT sa.state, COUNT(*) AS n FROM scheduled_activities sa JOIN time_slots ts ON ts.id = sa.time_slot_id
		${admin ? '' : `WHERE (sa.submitted_by_id = ? OR ${ownedBy('event_creators', 'ts.event_id')})`}
		GROUP BY sa.state`,
		admin ? [] : [user.id, user.id]
	);
	for (const row of scheduleRows) {
		states[String(row.state) as ScheduledActivityState] = Number(row.n);
	}
	return {
		events: await count('SELECT COUNT(*) AS n FROM events e WHERE %SCOPE%', eventScope),
		upcoming_events: await count(
			'SELECT COUNT(*) AS n FROM events e WHERE e.starts_at >= ? AND %SCOPE%',
			eventScope,
			[upcomingThreshold(ctx.now())]
		),
		venues: await count(
			'SELECT COUNT(*) AS n FROM venues v WHERE %SCOPE%',
			ownedBy('venue_creators', 'v.id')
		),
		activities: await count(
			'SELECT COUNT(*) AS n FROM activities a WHERE %SCOPE%',
			ownedBy('activity_creators', 'a.id')
		),
		time_slots: await count(
			'SELECT COUNT(*) AS n FROM time_slots ts WHERE %SCOPE%',
			ownedBy('event_creators', 'ts.event_id')
		),
		scheduled_activities: states,
		// QUIRKS-1 Q-32: user management only exists on the web target.
		users:
			admin && ctx.mode === 'web'
				? Number((await db.get<{ n: number }>('SELECT COUNT(*) AS n FROM users'))?.n ?? 0)
				: null
	};
}

export const dashboardCommands = {
	get_dashboard: { access: 'user', handler: getDashboard }
} as const;
