//! Back-office dashboard (ADM-002, OQ-028): port of `src/lib/backend/commands/dashboard.ts`.
//! Every user gets the same cards; counters are scoped to what the user created (admins: all).

use rusqlite::{params, Connection};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use crate::context::{Ctx, Mode};
use crate::entities::events::upcoming_threshold;
use crate::entities::scheduled_activities::STATES;
use crate::entities::users::CurrentUser;
use crate::error::AppResult;
use crate::permissions::{is_admin, owner_scope};
use crate::sql::{all, count};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct DashboardData {
    pub events: i64,
    pub upcoming_events: i64,
    pub venues: i64,
    pub activities: i64,
    pub time_slots: i64,
    /// Count per state (the four states are always present, in their canonical order).
    pub scheduled_activities: Map<String, Value>,
    /// Admins only (`None` for others).
    pub users: Option<i64>,
}

/// `get_dashboard`.
pub fn get(conn: &Connection, ctx: &Ctx, user: &CurrentUser) -> AppResult<DashboardData> {
    let scope = owner_scope(user);
    let mut states: Map<String, Value> = STATES
        .iter()
        .map(|s| (s.to_string(), Value::from(0)))
        .collect();
    let counts = all(
        conn,
        "SELECT sa.state, COUNT(*) FROM scheduled_activities sa
         JOIN time_slots ts ON ts.id = sa.time_slot_id
         WHERE ?1 IS NULL OR sa.submitted_by_id = ?1
            OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = ts.event_id AND c.user_id = ?1)
         GROUP BY sa.state",
        [scope],
        |r| Ok((r.get::<_, String>(0)?, r.get::<_, i64>(1)?)),
    )?;
    for (state, n) in counts {
        states.insert(state, Value::from(n));
    }
    Ok(DashboardData {
        events: count(
            conn,
            "SELECT COUNT(*) FROM events e
             WHERE ?1 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = e.id AND c.user_id = ?1)",
            [scope],
        )?,
        upcoming_events: count(
            conn,
            "SELECT COUNT(*) FROM events e
             WHERE e.starts_at >= ?1
               AND (?2 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = e.id AND c.user_id = ?2))",
            params![upcoming_threshold(&ctx.now), scope],
        )?,
        venues: count(
            conn,
            "SELECT COUNT(*) FROM venues v
             WHERE ?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = v.id AND c.user_id = ?1)",
            [scope],
        )?,
        activities: count(
            conn,
            "SELECT COUNT(*) FROM activities a
             WHERE ?1 IS NULL OR EXISTS (SELECT 1 FROM activity_creators c WHERE c.activity_id = a.id AND c.user_id = ?1)",
            [scope],
        )?,
        time_slots: count(
            conn,
            "SELECT COUNT(*) FROM time_slots ts
             WHERE ?1 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = ts.event_id AND c.user_id = ?1)",
            [scope],
        )?,
        scheduled_activities: states,
        // QUIRKS-1 Q-32: user management only exists on the web target.
        users: if is_admin(Some(user)) && ctx.mode == Mode::Web {
            Some(count(conn, "SELECT COUNT(*) FROM users", [])?)
        } else {
            None
        },
    })
}
