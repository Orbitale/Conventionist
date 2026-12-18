//! Volunteer shifts (V-04, V-05, docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.4): port of
//! `src/lib/backend/commands/volunteer-shifts.ts`. Editing needs `volunteer_team.manage` on the
//! shift's team; seeing them `volunteer.view`. Shifts may lie outside the event's dates (set-up,
//! tear-down: BR-V-01) and may be attached to an activity time slot of the same event (BR-V-03).

use rusqlite::{params, Connection, OptionalExtension, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::users::CurrentUser;
use crate::entities::volunteer_common::{
    capacity_of, deny_unless_team_manager, deny_unless_viewer, fill_status, non_negative_integer,
    FillStatus,
};
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{DateTimeString, DeleteBlocker, DependentKind, Id, Paginated};
use crate::permissions::owner_scope;
use crate::sql::{all, api_datetime, format_db_datetime, new_id, one};
use crate::validation::{
    collect, optional_id, required_datetime, required_id, validate_date_range,
};

/// The activity time slot a volunteer shift is attached to (V-05).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerShiftTimeSlot {
    pub id: Id,
    pub booth_label: String,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    /// Name of the accepted activity of the slot, `None` when none.
    pub activity_name: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerShift {
    pub id: Id,
    pub post_id: Id,
    pub post_name: String,
    pub team_id: Id,
    pub team_name: String,
    pub team_color: Option<String>,
    pub event_id: Id,
    pub event_name: String,
    pub booth_label: Option<String>,
    pub time_slot_id: Option<Id>,
    pub time_slot: Option<VolunteerShiftTimeSlot>,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub min_volunteers: i64,
    /// `None` = `min_volunteers` (BR-V-02).
    pub max_volunteers: Option<i64>,
    /// `max_volunteers ?? min_volunteers`.
    pub capacity: i64,
    pub is_open: bool,
    pub confirmed_count: i64,
    pub waitlisted_count: i64,
    pub fill_status: FillStatus,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("starts_at", "vs.starts_at"),
        ("post_name", "vp.name COLLATE NOCASE"),
        ("team_name", "vt.name COLLATE NOCASE"),
    ],
    default: ("starts_at", "asc"),
    tie_breaker: "vs.id",
};

/// A shift (`vs`), its post (`vp`), team (`vt`), event (`e`), the post's booth label, counts.
const SELECT: &str = "SELECT vs.id, vs.post_id, vp.name AS post_name, vp.team_id,
        vt.name AS team_name, vt.color AS team_color, vt.event_id, e.name AS event_name,
        (SELECT v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name
         FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
              JOIN venues v ON v.id = f.venue_id
         WHERE b.id = vp.booth_id) AS booth_label,
        vs.time_slot_id, vs.starts_at, vs.ends_at, vs.min_volunteers, vs.max_volunteers, vs.is_open,
        (SELECT COUNT(*) FROM volunteer_assignments a
         WHERE a.shift_id = vs.id AND a.status = 'confirmed') AS confirmed_count,
        (SELECT COUNT(*) FROM volunteer_assignments a
         WHERE a.shift_id = vs.id AND a.status = 'waitlisted') AS waitlisted_count,
        vs.created_at, vs.updated_at
    FROM volunteer_shifts vs JOIN volunteer_posts vp ON vp.id = vs.post_id
         JOIN volunteer_teams vt ON vt.id = vp.team_id JOIN events e ON e.id = vt.event_id";

/// Row mapping, without `time_slot` (see [`with_time_slot`]).
fn to_shift(row: &Row) -> rusqlite::Result<VolunteerShift> {
    let min: i64 = row.get("min_volunteers")?;
    let max: Option<i64> = row.get("max_volunteers")?;
    let capacity = capacity_of(min, max);
    let confirmed: i64 = row.get("confirmed_count")?;
    Ok(VolunteerShift {
        id: row.get("id")?,
        post_id: row.get("post_id")?,
        post_name: row.get("post_name")?,
        team_id: row.get("team_id")?,
        team_name: row.get("team_name")?,
        team_color: row.get("team_color")?,
        event_id: row.get("event_id")?,
        event_name: row.get("event_name")?,
        booth_label: row.get("booth_label")?,
        time_slot_id: row.get("time_slot_id")?,
        time_slot: None,
        starts_at: api_datetime(row, "starts_at")?,
        ends_at: api_datetime(row, "ends_at")?,
        min_volunteers: min,
        max_volunteers: max,
        capacity,
        is_open: row.get("is_open")?,
        confirmed_count: confirmed,
        waitlisted_count: row.get("waitlisted_count")?,
        fill_status: fill_status(min, capacity, confirmed),
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

/// Fills `time_slot` (V-05): BR-050 booth label, dates, and the name of the accepted activity
/// (the first accepted schedule by `updated_at`, id).
fn with_time_slot(conn: &Connection, mut shift: VolunteerShift) -> AppResult<VolunteerShift> {
    let Some(time_slot_id) = &shift.time_slot_id else {
        return Ok(shift);
    };
    shift.time_slot = conn
        .query_row(
            "SELECT ts.id, v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS booth_label,
                    ts.starts_at, ts.ends_at,
                    (SELECT ac.name FROM scheduled_activities sa JOIN activities ac ON ac.id = sa.activity_id
                     WHERE sa.time_slot_id = ts.id AND sa.state = 'accepted'
                     ORDER BY sa.updated_at, sa.id LIMIT 1) AS activity_name
             FROM time_slots ts JOIN booths b ON b.id = ts.booth_id JOIN rooms r ON r.id = b.room_id
                  JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
             WHERE ts.id = ?1",
            [time_slot_id],
            |row| {
                Ok(VolunteerShiftTimeSlot {
                    id: row.get("id")?,
                    booth_label: row.get("booth_label")?,
                    starts_at: api_datetime(row, "starts_at")?,
                    ends_at: api_datetime(row, "ends_at")?,
                    activity_name: row.get("activity_name")?,
                })
            },
        )
        .optional()?;
    Ok(shift)
}

/// `list_volunteer_shifts`: shifts of the events the user created or leads a team of (admin:
/// all), optionally of one event / team / post.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    event_id: Option<String>,
    team_id: Option<String>,
    post_id: Option<String>,
) -> AppResult<Paginated<VolunteerShift>> {
    let page = paginate(
        conn,
        &format!(
            "{SELECT}
             WHERE (?1 IS NULL
                    OR EXISTS (SELECT 1 FROM event_creators sc WHERE sc.event_id = vt.event_id AND sc.user_id = ?1)
                    OR EXISTS (SELECT 1 FROM volunteer_team_leads sl JOIN volunteer_teams st ON st.id = sl.team_id
                               WHERE st.event_id = vt.event_id AND sl.user_id = ?1))
               AND (?2 IS NULL OR vt.event_id = ?2)
               AND (?3 IS NULL OR vp.team_id = ?3)
               AND (?4 IS NULL OR vs.post_id = ?4)
               AND search_match(?5, vp.name, vt.name)"
        ),
        params![owner_scope(user), event_id, team_id, post_id, list.search],
        list,
        to_shift,
    )?;
    let items = page
        .items
        .into_iter()
        .map(|shift| with_time_slot(conn, shift))
        .collect::<AppResult<_>>()?;
    Ok(Paginated { items, ..page })
}

/// The shift `id`, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<VolunteerShift> {
    let shift = one(conn, &format!("{SELECT} WHERE vs.id = ?1"), [id], to_shift)?;
    with_time_slot(conn, shift)
}

/// The shift, if the user has `volunteer.view` on its event (`not_found`, then `forbidden`).
pub fn find_visible(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<VolunteerShift> {
    let shift = find(conn, id)?;
    deny_unless_viewer(conn, ctx, &shift.event_id)?;
    Ok(shift)
}

/// The shift, if the user has `volunteer_team.manage` on its team (`not_found`, then
/// `forbidden`).
pub fn find_managed(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<VolunteerShift> {
    let shift = find(conn, id)?;
    deny_unless_team_manager(conn, ctx, &shift.event_id, &shift.team_id)?;
    Ok(shift)
}

/// Shifts of an event, in planning order (`starts_at`, post name, id).
pub fn of_event(conn: &Connection, event_id: &str) -> AppResult<Vec<VolunteerShift>> {
    all(
        conn,
        &format!(
            "{SELECT} WHERE vt.event_id = ?1 ORDER BY vs.starts_at, vp.name COLLATE NOCASE, vs.id"
        ),
        [event_id],
        to_shift,
    )?
    .into_iter()
    .map(|shift| with_time_slot(conn, shift))
    .collect()
}

/// `payload` of `create_volunteer_shift` / `update_volunteer_shift` (PUT: omitted fields take
/// their defaults).
pub struct VolunteerShiftInput {
    pub post_id: String,
    pub time_slot_id: Option<String>,
    /// DB datetimes.
    pub starts_at: String,
    pub ends_at: String,
    pub min_volunteers: i64,
    pub max_volunteers: Option<i64>,
    pub is_open: bool,
}

impl VolunteerShiftInput {
    /// Violations, in this order: `post_id` (required; unknown → `validators.not_found`; update:
    /// another post → `validators.cannot_change`), `starts_at`, `ends_at`, BR-V-01,
    /// `min_volunteers`, `max_volunteers` (`validators.integer_invalid`, then
    /// `validators.max_below_min`), `time_slot_id` (unknown → `validators.not_found`, another
    /// event → `validators.time_slot_not_in_event`). On create, an existing post the user cannot
    /// manage → `forbidden` at once.
    pub fn from_payload(
        conn: &Connection,
        ctx: &Ctx,
        payload: &Value,
        current: Option<&VolunteerShift>,
    ) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let v = &mut violations;
        let post_id = required_id(&payload, "post_id", v)?;
        let mut event_id: Option<String> = None;
        if current.is_some_and(|shift| !post_id.is_empty() && shift.post_id != post_id) {
            v.push(Violation::new("post_id", "validators.cannot_change"));
        } else if !post_id.is_empty() {
            let post: Option<(String, String)> = conn
                .query_row(
                    "SELECT vt.event_id, vp.team_id FROM volunteer_posts vp
                          JOIN volunteer_teams vt ON vt.id = vp.team_id
                     WHERE vp.id = ?1",
                    [&post_id],
                    |r| Ok((r.get(0)?, r.get(1)?)),
                )
                .optional()?;
            match post {
                None => v.push(Violation::new("post_id", "validators.not_found")),
                Some((post_event_id, team_id)) => {
                    if current.is_none() {
                        deny_unless_team_manager(conn, ctx, &post_event_id, &team_id)?;
                    }
                    event_id = Some(post_event_id);
                }
            }
        }
        let starts_at = required_datetime(&payload, "starts_at", v)?;
        let ends_at = required_datetime(&payload, "ends_at", v)?;
        validate_date_range(starts_at.as_deref(), ends_at.as_deref(), v);
        let min = non_negative_integer(&payload, "min_volunteers", v, Some(1), false)?.unwrap_or(1);
        let min_valid = !v
            .iter()
            .any(|violation| violation.field == "min_volunteers");
        let max = non_negative_integer(&payload, "max_volunteers", v, None, true)?;
        if max.is_some_and(|max| min_valid && max < min) {
            v.push(Violation::new("max_volunteers", "validators.max_below_min"));
        }
        let is_open = payload.boolean("is_open", Some(true))?;
        let time_slot_id = optional_id(&payload, "time_slot_id")?;
        if let Some(time_slot_id) = &time_slot_id {
            let slot_event_id: Option<String> = conn
                .query_row(
                    "SELECT event_id FROM time_slots WHERE id = ?1",
                    [time_slot_id],
                    |r| r.get(0),
                )
                .optional()?;
            match slot_event_id {
                None => v.push(Violation::new("time_slot_id", "validators.not_found")),
                Some(slot_event) if event_id.as_ref().is_some_and(|id| *id != slot_event) => {
                    v.push(Violation::new(
                        "time_slot_id",
                        "validators.time_slot_not_in_event",
                    ));
                }
                Some(_) => {}
            }
        }
        collect(violations)?;
        Ok(VolunteerShiftInput {
            post_id,
            time_slot_id,
            starts_at: starts_at.unwrap_or_default(),
            ends_at: ends_at.unwrap_or_default(),
            min_volunteers: min,
            max_volunteers: max,
            is_open,
        })
    }
}

/// `create_volunteer_shift` (the post was checked by [`VolunteerShiftInput::from_payload`]).
pub fn create(
    conn: &Connection,
    ctx: &Ctx,
    input: VolunteerShiftInput,
) -> AppResult<VolunteerShift> {
    let id = new_id();
    conn.execute(
        "INSERT INTO volunteer_shifts (id, post_id, time_slot_id, starts_at, ends_at,
             min_volunteers, max_volunteers, is_open, created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?9)",
        params![
            id,
            input.post_id,
            input.time_slot_id,
            input.starts_at,
            input.ends_at,
            input.min_volunteers,
            input.max_volunteers,
            input.is_open,
            format_db_datetime(&ctx.now)
        ],
    )?;
    find(conn, &id)
}

/// `update_volunteer_shift`: the post never changes.
pub fn update(
    conn: &Connection,
    ctx: &Ctx,
    shift: &VolunteerShift,
    input: VolunteerShiftInput,
) -> AppResult<VolunteerShift> {
    conn.execute(
        "UPDATE volunteer_shifts SET time_slot_id = ?1, starts_at = ?2, ends_at = ?3,
             min_volunteers = ?4, max_volunteers = ?5, is_open = ?6, updated_at = ?7
         WHERE id = ?8",
        params![
            input.time_slot_id,
            input.starts_at,
            input.ends_at,
            input.min_volunteers,
            input.max_volunteers,
            input.is_open,
            format_db_datetime(&ctx.now),
            shift.id
        ],
    )?;
    find(conn, &shift.id)
}

/// `delete_volunteer_shift`: refused while the shift has assignments, confirmed or waitlisted
/// (BR-V-16).
pub fn delete(conn: &Connection, shift: &VolunteerShift) -> AppResult<()> {
    let assignments = shift.confirmed_count + shift.waitlisted_count;
    if assignments > 0 {
        return Err(AppError::has_dependents(vec![DeleteBlocker::new(
            DependentKind::VolunteerAssignment,
            assignments,
        )]));
    }
    conn.execute("DELETE FROM volunteer_shifts WHERE id = ?1", [&shift.id])?;
    Ok(())
}
