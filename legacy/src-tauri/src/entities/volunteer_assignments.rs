//! Assignments and attendance managed by the organisers and team leads (V-09, V-11, V-12,
//! docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.6): port of
//! `src/lib/backend/commands/volunteer-assignments.ts`. Every command needs
//! `volunteer_team.manage` on the team of the shift.

use rusqlite::{params, Connection, OptionalExtension, Row};
use serde::{Deserialize, Serialize};

use crate::context::Ctx;
use crate::entities::volunteer_common::{
    confirmed_count, deny_unless_team_manager, has_confirmed_overlap, insert_assignment,
    is_available, minutes_between, remove_assignment, to_db,
};
use crate::entities::volunteer_shifts;
use crate::error::{AppError, AppResult, Violation};
use crate::models::{DateTimeString, Id};
use crate::sql::{
    all, api_datetime, api_to_db_datetime, exists, format_db_datetime, nullable_api_datetime, one,
};
use crate::validation::js_trim;

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerAssignment {
    pub id: Id,
    pub shift_id: Id,
    pub volunteer_id: Id,
    pub volunteer_name: String,
    /// `confirmed` (counts in the shift's capacity) or `waitlisted`.
    pub status: String,
    pub checked_in_at: Option<DateTimeString>,
    pub checked_out_at: Option<DateTimeString>,
    pub no_show: bool,
    /// Duration of the shift when `confirmed`, else 0 (BR-V-14).
    pub planned_minutes: i64,
    /// `checked_out_at − checked_in_at` when both are set, else 0.
    pub worked_minutes: i64,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

impl VolunteerAssignment {
    pub fn is_confirmed(&self) -> bool {
        self.status == "confirmed"
    }
}

pub const SELECT: &str = "SELECT a.id, a.shift_id, a.volunteer_id, vo.name AS volunteer_name,
        a.status, a.checked_in_at, a.checked_out_at, a.no_show, a.created_at, a.updated_at,
        vs.starts_at AS shift_starts_at, vs.ends_at AS shift_ends_at
    FROM volunteer_assignments a JOIN volunteers vo ON vo.id = a.volunteer_id
         JOIN volunteer_shifts vs ON vs.id = a.shift_id";

pub fn to_assignment(row: &Row) -> rusqlite::Result<VolunteerAssignment> {
    let status: String = row.get("status")?;
    let checked_in_at: Option<String> = row.get("checked_in_at")?;
    let checked_out_at: Option<String> = row.get("checked_out_at")?;
    let planned_minutes = if status == "confirmed" {
        minutes_between(
            &row.get::<_, String>("shift_starts_at")?,
            &row.get::<_, String>("shift_ends_at")?,
        )
    } else {
        0
    };
    let worked_minutes = match (&checked_in_at, &checked_out_at) {
        (Some(start), Some(end)) => minutes_between(start, end),
        _ => 0,
    };
    Ok(VolunteerAssignment {
        id: row.get("id")?,
        shift_id: row.get("shift_id")?,
        volunteer_id: row.get("volunteer_id")?,
        volunteer_name: row.get("volunteer_name")?,
        status,
        checked_in_at: nullable_api_datetime(checked_in_at),
        checked_out_at: nullable_api_datetime(checked_out_at),
        no_show: row.get("no_show")?,
        planned_minutes,
        worked_minutes,
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

/// The assignment `id`, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<VolunteerAssignment> {
    one(
        conn,
        &format!("{SELECT} WHERE a.id = ?1"),
        [id],
        to_assignment,
    )
}

/// Assignments of a shift: confirmed first, then waitlisted, each by `created_at`, id.
pub fn of_shift(conn: &Connection, shift_id: &str) -> AppResult<Vec<VolunteerAssignment>> {
    all(
        conn,
        &format!(
            "{SELECT} WHERE a.shift_id = ?1
             ORDER BY CASE a.status WHEN 'confirmed' THEN 0 ELSE 1 END, a.created_at, a.id"
        ),
        [shift_id],
        to_assignment,
    )
}

/// What the permission checks of an assignment need: its event, its team, the account of its
/// volunteer.
pub struct AssignmentOwners {
    pub event_id: Id,
    pub team_id: Id,
    pub volunteer_user_id: Option<Id>,
}

/// The assignment and its owners (`not_found` if missing).
pub fn find_with_owners(
    conn: &Connection,
    id: &str,
) -> AppResult<(VolunteerAssignment, AssignmentOwners)> {
    let assignment = find(conn, id)?;
    let owners = one(
        conn,
        "SELECT vt.event_id, vt.id AS team_id, vo.user_id FROM volunteer_assignments a
              JOIN volunteer_shifts vs ON vs.id = a.shift_id
              JOIN volunteer_posts vp ON vp.id = vs.post_id
              JOIN volunteer_teams vt ON vt.id = vp.team_id
              JOIN volunteers vo ON vo.id = a.volunteer_id
         WHERE a.id = ?1",
        [id],
        |r| {
            Ok(AssignmentOwners {
                event_id: r.get(0)?,
                team_id: r.get(1)?,
                volunteer_user_id: r.get(2)?,
            })
        },
    )?;
    Ok((assignment, owners))
}

/// The assignment, if the user has `volunteer_team.manage` on the team of its shift
/// (`not_found`, then `forbidden`).
pub fn find_managed(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<VolunteerAssignment> {
    let (assignment, owners) = find_with_owners(conn, id)?;
    deny_unless_team_manager(conn, ctx, &owners.event_id, &owners.team_id)?;
    Ok(assignment)
}

/// `assign_volunteer` (BR-V-09): `not_found` (shift, then volunteer) → `forbidden` → conflicts
/// in this order: other event, already on the shift, not accepted, overlap, full, unavailable
/// (skipped with `force`). Result: a `confirmed` assignment. `is_open` does not apply here.
pub fn assign(
    conn: &Connection,
    ctx: &Ctx,
    shift_id: &str,
    volunteer_id: &str,
    force: bool,
) -> AppResult<VolunteerAssignment> {
    let shift = volunteer_shifts::find(conn, shift_id)?;
    let (event_id, status): (String, String) = conn
        .query_row(
            "SELECT event_id, status FROM volunteers WHERE id = ?1",
            [volunteer_id],
            |r| Ok((r.get(0)?, r.get(1)?)),
        )
        .optional()?
        .ok_or_else(AppError::not_found)?;
    deny_unless_team_manager(conn, ctx, &shift.event_id, &shift.team_id)?;
    let (starts_at, ends_at) = (to_db(&shift.starts_at), to_db(&shift.ends_at));
    if event_id != shift.event_id {
        return Err(AppError::conflict("errors.volunteer_wrong_event"));
    }
    if is_on_shift(conn, &shift.id, volunteer_id)? {
        return Err(AppError::conflict("errors.volunteer_already_assigned"));
    }
    if status != "accepted" {
        return Err(AppError::conflict("errors.volunteer_not_accepted"));
    }
    if has_confirmed_overlap(conn, volunteer_id, &shift.id, &starts_at, &ends_at)? {
        return Err(AppError::conflict("errors.volunteer_overlap"));
    }
    if confirmed_count(conn, &shift.id)? >= shift.capacity {
        return Err(AppError::conflict("errors.volunteer_shift_full"));
    }
    if !force && !is_available(conn, volunteer_id, &starts_at, &ends_at)? {
        return Err(AppError::conflict("errors.volunteer_unavailable"));
    }
    let id = insert_assignment(conn, &shift.id, volunteer_id, "confirmed", &ctx.now)?;
    find(conn, &id)
}

/// The volunteer already has an assignment (any status) on the shift.
pub fn is_on_shift(conn: &Connection, shift_id: &str, volunteer_id: &str) -> AppResult<bool> {
    exists(
        conn,
        "SELECT 1 FROM volunteer_assignments WHERE shift_id = ?1 AND volunteer_id = ?2",
        [shift_id, volunteer_id],
    )
}

/// Deletes an assignment (checked in or not) and promotes the waiting list (BR-V-11).
pub fn remove(conn: &Connection, ctx: &Ctx, assignment: &VolunteerAssignment) -> AppResult<()> {
    let tx = conn.unchecked_transaction()?;
    remove_assignment(
        &tx,
        &assignment.id,
        &assignment.shift_id,
        assignment.is_confirmed(),
        &ctx.now,
    )?;
    tx.commit()?;
    Ok(())
}

fn require_confirmed(assignment: &VolunteerAssignment) -> AppResult<()> {
    if assignment.is_confirmed() {
        Ok(())
    } else {
        Err(AppError::conflict("errors.volunteer_not_confirmed"))
    }
}

/// `check_in_volunteer` (BR-V-12): `checked_in_at` = now, `checked_out_at` = `NULL`,
/// `no_show` = 0.
pub fn check_in(
    conn: &Connection,
    ctx: &Ctx,
    assignment: &VolunteerAssignment,
) -> AppResult<VolunteerAssignment> {
    require_confirmed(assignment)?;
    conn.execute(
        "UPDATE volunteer_assignments SET checked_in_at = ?1, checked_out_at = NULL, no_show = 0,
             updated_at = ?1
         WHERE id = ?2",
        params![format_db_datetime(&ctx.now), assignment.id],
    )?;
    find(conn, &assignment.id)
}

/// `check_out_volunteer` (BR-V-12): `at` (default now). Order: `at` unparsable
/// (`validators.datetime_invalid`) → not confirmed → not checked in → `at` before the arrival
/// (`validators.check_out_before_check_in`).
pub fn check_out(
    conn: &Connection,
    ctx: &Ctx,
    assignment: &VolunteerAssignment,
    at: Option<&str>,
) -> AppResult<VolunteerAssignment> {
    let now = format_db_datetime(&ctx.now);
    let at = match at.map(js_trim).filter(|at| !at.is_empty()) {
        Some(raw) => api_to_db_datetime(raw).ok_or_else(|| {
            AppError::validation(vec![Violation::new("at", "validators.datetime_invalid")])
        })?,
        None => now.clone(),
    };
    require_confirmed(assignment)?;
    let Some(checked_in_at) = &assignment.checked_in_at else {
        return Err(AppError::conflict("errors.volunteer_not_checked_in"));
    };
    if at < to_db(checked_in_at) {
        return Err(AppError::validation(vec![Violation::new(
            "at",
            "validators.check_out_before_check_in",
        )]));
    }
    conn.execute(
        "UPDATE volunteer_assignments SET checked_out_at = ?1, updated_at = ?2 WHERE id = ?3",
        params![at, now, assignment.id],
    )?;
    find(conn, &assignment.id)
}

/// `mark_volunteer_no_show` (BR-V-12): arrival and departure cleared, `no_show` = 1.
pub fn mark_no_show(
    conn: &Connection,
    ctx: &Ctx,
    assignment: &VolunteerAssignment,
) -> AppResult<VolunteerAssignment> {
    require_confirmed(assignment)?;
    conn.execute(
        "UPDATE volunteer_assignments SET checked_in_at = NULL, checked_out_at = NULL, no_show = 1,
             updated_at = ?1
         WHERE id = ?2",
        params![format_db_datetime(&ctx.now), assignment.id],
    )?;
    find(conn, &assignment.id)
}

/// `reset_volunteer_attendance` (BR-V-12): arrival, departure and absence cleared.
pub fn reset_attendance(
    conn: &Connection,
    ctx: &Ctx,
    assignment: &VolunteerAssignment,
) -> AppResult<VolunteerAssignment> {
    require_confirmed(assignment)?;
    conn.execute(
        "UPDATE volunteer_assignments SET checked_in_at = NULL, checked_out_at = NULL, no_show = 0,
             updated_at = ?1
         WHERE id = ?2",
        params![format_db_datetime(&ctx.now), assignment.id],
    )?;
    find(conn, &assignment.id)
}
