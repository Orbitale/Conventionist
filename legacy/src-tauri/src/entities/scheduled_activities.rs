//! Scheduled activities (ADM-012..014): an activity proposed on a time slot, and its review
//! (port of `src/lib/backend/commands/scheduled-activities.ts`, legacy
//! `src/Entity/ScheduledActivity.php`). Permissions use the creators of the slot's event.

use chrono::NaiveDateTime;
use rusqlite::{params, Connection, OptionalExtension, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::users::{self, CurrentUser};
use crate::entities::{activities, events, time_slots};
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{DateTimeString, Id, Paginated};
use crate::permissions::{
    can_change_state, deny_unless_granted, is_admin, owner_scope, Permission, Subject,
};
use crate::sql::{all, api_datetime, exists, format_db_datetime, new_id, one};
use crate::validation::{collect, required_id};

pub const STATES: [&str; 4] = ["created", "pending_review", "rejected", "accepted"];

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ScheduledActivity {
    pub id: Id,
    pub state: String,
    pub activity_id: Id,
    pub activity_name: String,
    pub time_slot_id: Id,
    pub event_id: Id,
    pub event_name: String,
    pub booth_id: Id,
    pub booth_name: String,
    /// `"<venue> - <floor> - <room> - <booth>"` (BR-050).
    pub booth_label: String,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub submitted_by_id: Option<Id>,
    pub submitted_by_username: Option<String>,
    /// `state` is `created` or `pending_review` (ScheduledActivity::canChangeState).
    pub can_change_state: bool,
    pub attendees_count: i64,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("starts_at", "ts.starts_at"),
        ("state", "sa.state"),
        ("activity_name", "a.name COLLATE NOCASE"),
        ("created_at", "sa.created_at"),
    ],
    default: ("starts_at", "asc"),
    tie_breaker: "sa.id",
};

const SELECT: &str = "SELECT sa.id, sa.state, sa.activity_id, a.name AS activity_name,
        sa.time_slot_id, ts.event_id, e.name AS event_name, ts.booth_id, b.name AS booth_name,
        v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS booth_label,
        ts.starts_at, ts.ends_at, sa.submitted_by_id, u.username AS submitted_by_username,
        (SELECT COUNT(*) FROM attendees at WHERE at.scheduled_activity_id = sa.id) AS attendees_count,
        sa.created_at, sa.updated_at
    FROM scheduled_activities sa JOIN activities a ON a.id = sa.activity_id
         JOIN time_slots ts ON ts.id = sa.time_slot_id JOIN events e ON e.id = ts.event_id
         JOIN booths b ON b.id = ts.booth_id JOIN rooms r ON r.id = b.room_id
         JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
         LEFT JOIN users u ON u.id = sa.submitted_by_id";

fn to_scheduled_activity(row: &Row) -> rusqlite::Result<ScheduledActivity> {
    let state: String = row.get("state")?;
    Ok(ScheduledActivity {
        id: row.get("id")?,
        can_change_state: can_change_state(&state),
        state,
        activity_id: row.get("activity_id")?,
        activity_name: row.get("activity_name")?,
        time_slot_id: row.get("time_slot_id")?,
        event_id: row.get("event_id")?,
        event_name: row.get("event_name")?,
        booth_id: row.get("booth_id")?,
        booth_name: row.get("booth_name")?,
        booth_label: row.get("booth_label")?,
        starts_at: api_datetime(row, "starts_at")?,
        ends_at: api_datetime(row, "ends_at")?,
        submitted_by_id: row.get("submitted_by_id")?,
        submitted_by_username: row.get("submitted_by_username")?,
        attendees_count: row.get("attendees_count")?,
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

/// `ScheduleActivityState::getColor()` (BR-015).
pub fn state_color(state: &str) -> &'static str {
    match state {
        "pending_review" => "#ffc107",
        "rejected" => "#dc3545",
        "accepted" => "#198754",
        _ => "#343a40",
    }
}

/// `list_scheduled_activities`: the schedules the user submitted or that are on their events
/// (admin: all), optionally of one event/slot/activity/state.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    event_id: Option<String>,
    time_slot_id: Option<String>,
    activity_id: Option<String>,
    state: Option<String>,
) -> AppResult<Paginated<ScheduledActivity>> {
    paginate(
        conn,
        &format!(
            "{SELECT}
             WHERE (?1 IS NULL OR sa.submitted_by_id = ?1
                    OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = ts.event_id AND c.user_id = ?1))
               AND (?2 IS NULL OR ts.event_id = ?2)
               AND (?3 IS NULL OR sa.time_slot_id = ?3)
               AND (?4 IS NULL OR sa.activity_id = ?4)
               AND (?5 IS NULL OR sa.state = ?5)
               AND search_match(?6, a.name, e.name, b.name, u.username)"
        ),
        params![
            owner_scope(user),
            event_id,
            time_slot_id,
            activity_id,
            state,
            list.search
        ],
        list,
        to_scheduled_activity,
    )
}

/// The schedule `id`, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<ScheduledActivity> {
    one(
        conn,
        &format!("{SELECT} WHERE sa.id = ?1"),
        [id],
        to_scheduled_activity,
    )
}

/// The schedule, if the user may see it: creator of the event or submitter (`not_found`, then
/// `forbidden`).
pub fn find_visible(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<ScheduledActivity> {
    let schedule = find(conn, id)?;
    let subject = Subject {
        creator_ids: events::creator_ids(conn, &schedule.event_id)?,
        submitted_by_id: schedule.submitted_by_id.clone(),
        schedule_state: Some(schedule.state.clone()),
    };
    deny_unless_granted(ctx, Permission::ScheduledActivityView, Some(&subject))?;
    Ok(schedule)
}

/// The schedule, if the user may review it (OQ-001: creator of the event; a final state is
/// reported later as a `conflict`).
pub fn find_reviewable(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<ScheduledActivity> {
    let schedule = find(conn, id)?;
    events::deny_unless(conn, ctx, Permission::EventEdit, &schedule.event_id)?;
    Ok(schedule)
}

/// BR-009 violations: on `activity_id`, plus an empty message on `time_slot_id`.
fn overlap() -> Vec<Violation> {
    vec![
        Violation::new("activity_id", "validators.schedule_overlap"),
        Violation::new("time_slot_id", ""),
    ]
}

/// `payload` of `create_scheduled_activity`.
pub struct ScheduledActivityInput {
    pub activity_id: String,
    pub time_slot_id: String,
}

impl ScheduledActivityInput {
    /// ADM-012 (same order as the TS `createScheduledActivity`): the activity must exist and be
    /// one the user can see (OQ-004); then the slot rules (F-04, BR-017, OQ-026, OQ-010): unknown
    /// slot, or slot of an unpublished event for a user who is neither admin nor creator of the
    /// event → `validators.not_found` (nothing leaks); then BR-009; then, for those users, a slot
    /// that is not open or whose event refuses proposals →
    /// `event.error.cannot_submit_activity_to_slot`. Admins and event creators may use any slot.
    pub fn from_payload(conn: &Connection, ctx: &Ctx, payload: &Value) -> AppResult<Self> {
        let user = ctx.user()?;
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let activity_id = required_id(&payload, "activity_id", &mut violations)?;
        let time_slot_id = required_id(&payload, "time_slot_id", &mut violations)?;
        if !activity_id.is_empty() {
            if exists(
                conn,
                "SELECT 1 FROM activities WHERE id = ?1",
                [&activity_id],
            )? {
                activities::find_granted(conn, ctx, Permission::ActivityView, &activity_id)?;
            } else {
                violations.push(Violation::new("activity_id", "validators.not_found"));
            }
        }
        if !time_slot_id.is_empty() {
            check_slot(conn, user, &time_slot_id, &mut violations)?;
        }
        collect(violations)?;
        Ok(ScheduledActivityInput {
            activity_id,
            time_slot_id,
        })
    }
}

fn check_slot(
    conn: &Connection,
    user: &CurrentUser,
    time_slot_id: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<()> {
    let slot: Option<(String, bool, bool, bool)> = conn
        .query_row(
            "SELECT ts.event_id, ts.is_open, e.is_published, e.allow_activity_registration
             FROM time_slots ts JOIN events e ON e.id = ts.event_id WHERE ts.id = ?1",
            [time_slot_id],
            |r| Ok((r.get(0)?, r.get(1)?, r.get(2)?, r.get(3)?)),
        )
        .optional()?;
    let Some((event_id, is_open, is_published, allows_proposals)) = slot else {
        violations.push(Violation::new("time_slot_id", "validators.not_found"));
        return Ok(());
    };
    let owner = is_admin(Some(user)) || events::creator_ids(conn, &event_id)?.contains(&user.id);
    if !owner && !is_published {
        violations.push(Violation::new("time_slot_id", "validators.not_found"));
    } else if time_slots::has_accepted_schedule(conn, time_slot_id)? {
        violations.extend(overlap());
    } else if !owner && (!is_open || !allows_proposals) {
        violations.push(Violation::new(
            "time_slot_id",
            "event.error.cannot_submit_activity_to_slot",
        ));
    }
    Ok(())
}

/// `create_scheduled_activity`: submitted by the current user.
pub fn create(
    conn: &Connection,
    ctx: &Ctx,
    user: &CurrentUser,
    input: ScheduledActivityInput,
) -> AppResult<ScheduledActivity> {
    let tx = conn.unchecked_transaction()?;
    // F-30 (parity with TS): BR-009 again inside the write transaction.
    if time_slots::has_accepted_schedule(&tx, &input.time_slot_id)? {
        return Err(AppError::validation(overlap()));
    }
    let id = insert(
        &tx,
        &input.activity_id,
        &input.time_slot_id,
        &user.id,
        &ctx.now,
    )?;
    tx.commit()?;
    find(conn, &id)
}

/// Inserts a schedule in state `created`, or `pending_review` when the submitter's e-mail is
/// confirmed (BR-011; always true for the local administrator). Returns its id.
pub fn insert(
    conn: &Connection,
    activity_id: &str,
    time_slot_id: &str,
    submitted_by_id: &str,
    now: &NaiveDateTime,
) -> AppResult<String> {
    let state = if users::email_confirmed(conn, submitted_by_id)? {
        "pending_review"
    } else {
        "created"
    };
    let id = new_id();
    conn.execute(
        "INSERT INTO scheduled_activities (id, state, activity_id, time_slot_id, submitted_by_id,
             created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?6)",
        params![
            id,
            state,
            activity_id,
            time_slot_id,
            submitted_by_id,
            format_db_datetime(now)
        ],
    )?;
    Ok(id)
}

/// Another schedule of the same slot is already accepted.
fn other_accepted(conn: &Connection, schedule: &ScheduledActivity) -> AppResult<bool> {
    exists(
        conn,
        "SELECT 1 FROM scheduled_activities WHERE time_slot_id = ?1 AND id <> ?2 AND state = 'accepted'",
        [&schedule.time_slot_id, &schedule.id],
    )
}

/// `accept_scheduled_activity` (BR-013 + OQ-014): refuses a final state
/// (`errors.schedule_state_final`) and a slot where another schedule is already accepted
/// (`errors.schedule_conflict`); otherwise rejects every other changeable schedule of the slot
/// and accepts this one, in one transaction.
pub fn accept(
    conn: &Connection,
    ctx: &Ctx,
    schedule: &ScheduledActivity,
) -> AppResult<ScheduledActivity> {
    if !schedule.can_change_state {
        return Err(AppError::conflict("errors.schedule_state_final"));
    }
    let now = format_db_datetime(&ctx.now);
    let tx = conn.unchecked_transaction()?;
    if other_accepted(&tx, schedule)? {
        return Err(AppError::conflict("errors.schedule_conflict"));
    }
    tx.execute(
        "UPDATE scheduled_activities SET state = 'rejected', updated_at = ?1
         WHERE time_slot_id = ?2 AND id <> ?3 AND state IN ('created', 'pending_review')",
        params![now, schedule.time_slot_id, schedule.id],
    )?;
    tx.execute(
        "UPDATE scheduled_activities SET state = 'accepted', updated_at = ?1 WHERE id = ?2",
        params![now, schedule.id],
    )?;
    tx.commit()?;
    find(conn, &schedule.id)
}

/// `preview_accept_scheduled_activity` (QUIRKS-1 Q-24): the proposals that accepting `schedule`
/// would reject (BR-013), for the confirmation dialog: the other schedules of the same slot in
/// `created`/`pending_review`, by `created_at` then `rowid`; empty when accepting would fail.
pub fn rejected_by_accepting(
    conn: &Connection,
    schedule: &ScheduledActivity,
) -> AppResult<Vec<ScheduledActivity>> {
    if !schedule.can_change_state || other_accepted(conn, schedule)? {
        return Ok(Vec::new());
    }
    all(
        conn,
        &format!(
            "{SELECT}
             WHERE sa.time_slot_id = ?1 AND sa.id <> ?2 AND sa.state IN ('created', 'pending_review')
             ORDER BY sa.created_at, sa.rowid"
        ),
        [&schedule.time_slot_id, &schedule.id],
        to_scheduled_activity,
    )
}

/// `reject_scheduled_activity` (BR-014): an accepted schedule cannot be rejected
/// (`errors.schedule_already_accepted`); rejecting a rejected one changes nothing.
pub fn reject(
    conn: &Connection,
    ctx: &Ctx,
    schedule: &ScheduledActivity,
) -> AppResult<ScheduledActivity> {
    if schedule.state == "accepted" {
        return Err(AppError::conflict("errors.schedule_already_accepted"));
    }
    if schedule.can_change_state {
        conn.execute(
            "UPDATE scheduled_activities SET state = 'rejected', updated_at = ?1 WHERE id = ?2",
            params![format_db_datetime(&ctx.now), schedule.id],
        )?;
    }
    find(conn, &schedule.id)
}
