//! Volunteers / applications entered or managed by the organisers (V-07, V-08, V-17,
//! docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.5): port of
//! `src/lib/backend/commands/volunteers.ts`. Seeing them needs `volunteer.view` (event creators +
//! every team lead of the event); creating, editing, deleting them and changing their status
//! `volunteering.manage` (event creators).

use rusqlite::{params, Connection, OptionalExtension, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::{check_one_of, Args};
use crate::context::Ctx;
use crate::entities::users::CurrentUser;
use crate::entities::volunteer_assignments;
use crate::entities::volunteer_common::{
    availabilities, change_volunteer_status, check_event_teams, deny_unless_manager,
    deny_unless_viewer, free_text, release_assignments, string_set, write_volunteer_lists,
    DbPeriod, STATUSES,
};
use crate::entities::volunteer_posts::{parse_string_list, string_list_json};
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{DateTimeString, DeleteBlocker, DependentKind, Id, Paginated, Ref};
use crate::permissions::owner_scope;
use crate::sql::{all, api_datetime, count, exists, format_db_datetime, new_id, one};
use crate::validation::{collect, nullable_text, required_id, required_text, validate_email};

/// A period the volunteer declared available (BR-V-05), API datetimes.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerAvailability {
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Volunteer {
    pub id: Id,
    pub event_id: Id,
    pub event_name: String,
    pub user_id: Option<Id>,
    pub username: Option<String>,
    pub name: String,
    pub email: Option<String>,
    pub phone: Option<String>,
    pub skills: Vec<String>,
    /// Written by the volunteer.
    pub message: String,
    /// Internal notes of the organisers (never sent by the volunteer-facing commands).
    pub notes: String,
    pub status: String,
    /// Preferred teams (ids, and `Ref`s sorted by name).
    pub team_ids: Vec<Id>,
    pub teams: Vec<Ref>,
    pub availabilities: Vec<VolunteerAvailability>,
    pub confirmed_count: i64,
    pub waitlisted_count: i64,
    /// BR-V-14, whole minutes.
    pub planned_minutes: i64,
    pub worked_minutes: i64,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "vo.name COLLATE NOCASE"),
        ("status", "vo.status"),
        ("created_at", "vo.created_at"),
    ],
    default: ("name", "asc"),
    tie_breaker: "vo.id",
};

pub const SELECT: &str = "SELECT vo.id, vo.event_id, e.name AS event_name, vo.user_id, u.username,
        vo.name, vo.email, vo.phone, vo.skills, vo.message, vo.notes, vo.status, vo.created_at,
        vo.updated_at
    FROM volunteers vo JOIN events e ON e.id = vo.event_id LEFT JOIN users u ON u.id = vo.user_id";

/// Row mapping, without the preferred teams, availabilities and figures (see [`complete`]).
pub fn to_volunteer(row: &Row) -> rusqlite::Result<Volunteer> {
    Ok(Volunteer {
        id: row.get("id")?,
        event_id: row.get("event_id")?,
        event_name: row.get("event_name")?,
        user_id: row.get("user_id")?,
        username: row.get("username")?,
        name: row.get("name")?,
        email: row.get("email")?,
        phone: row.get("phone")?,
        skills: parse_string_list(&row.get::<_, String>("skills")?),
        message: row.get("message")?,
        notes: row.get("notes")?,
        status: row.get("status")?,
        team_ids: Vec::new(),
        teams: Vec::new(),
        availabilities: Vec::new(),
        confirmed_count: 0,
        waitlisted_count: 0,
        planned_minutes: 0,
        worked_minutes: 0,
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

/// Preferred teams of a volunteer, by name then id.
pub fn preferred_teams(conn: &Connection, volunteer_id: &str) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT t.id, t.name FROM volunteer_team_preferences p
              JOIN volunteer_teams t ON t.id = p.team_id
         WHERE p.volunteer_id = ?1 ORDER BY t.name COLLATE NOCASE, t.id",
        [volunteer_id],
        Ref::from_row,
    )
}

/// Declared availabilities of a volunteer, sorted.
pub fn declared_availabilities(
    conn: &Connection,
    volunteer_id: &str,
) -> AppResult<Vec<VolunteerAvailability>> {
    all(
        conn,
        "SELECT starts_at, ends_at FROM volunteer_availabilities WHERE volunteer_id = ?1
         ORDER BY starts_at, ends_at, id",
        [volunteer_id],
        |r| {
            Ok(VolunteerAvailability {
                starts_at: api_datetime(r, "starts_at")?,
                ends_at: api_datetime(r, "ends_at")?,
            })
        },
    )
}

/// Fills the preferred teams, the availabilities and the figures summed over the assignments
/// (BR-V-14).
pub fn complete(conn: &Connection, mut volunteer: Volunteer) -> AppResult<Volunteer> {
    volunteer.teams = preferred_teams(conn, &volunteer.id)?;
    volunteer.team_ids = volunteer.teams.iter().map(|t| t.id.clone()).collect();
    volunteer.availabilities = declared_availabilities(conn, &volunteer.id)?;
    let assignments = all(
        conn,
        &format!(
            "{} WHERE a.volunteer_id = ?1",
            volunteer_assignments::SELECT
        ),
        [&volunteer.id],
        volunteer_assignments::to_assignment,
    )?;
    for assignment in assignments {
        if assignment.is_confirmed() {
            volunteer.confirmed_count += 1;
        } else {
            volunteer.waitlisted_count += 1;
        }
        volunteer.planned_minutes += assignment.planned_minutes;
        volunteer.worked_minutes += assignment.worked_minutes;
    }
    Ok(volunteer)
}

/// `list_volunteers`: applications of the events the user created or leads a team of (admin:
/// all), optionally of one event, status (already checked) and preferred team.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    event_id: Option<String>,
    status: Option<String>,
    team_id: Option<String>,
) -> AppResult<Paginated<Volunteer>> {
    let page = paginate(
        conn,
        &format!(
            "{SELECT}
             WHERE (?1 IS NULL
                    OR EXISTS (SELECT 1 FROM event_creators sc WHERE sc.event_id = vo.event_id AND sc.user_id = ?1)
                    OR EXISTS (SELECT 1 FROM volunteer_team_leads sl JOIN volunteer_teams st ON st.id = sl.team_id
                               WHERE st.event_id = vo.event_id AND sl.user_id = ?1))
               AND (?2 IS NULL OR vo.event_id = ?2)
               AND (?3 IS NULL OR vo.status = ?3)
               AND (?4 IS NULL OR EXISTS (SELECT 1 FROM volunteer_team_preferences tp
                                          WHERE tp.volunteer_id = vo.id AND tp.team_id = ?4))
               AND search_match(?5, vo.name, vo.email, vo.phone, vo.skills)"
        ),
        params![owner_scope(user), event_id, status, team_id, list.search],
        list,
        to_volunteer,
    )?;
    let items = page
        .items
        .into_iter()
        .map(|volunteer| complete(conn, volunteer))
        .collect::<AppResult<_>>()?;
    Ok(Paginated { items, ..page })
}

/// `status` filter of `list_volunteers`: `""` = none; else one of the statuses (`invalid_params`).
pub fn status_filter(status: Option<String>) -> AppResult<Option<String>> {
    match status {
        Some(status) if !status.is_empty() => {
            check_one_of("status", &status, &STATUSES)?;
            Ok(Some(status))
        }
        _ => Ok(None),
    }
}

/// The application `id`, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<Volunteer> {
    let volunteer = one(
        conn,
        &format!("{SELECT} WHERE vo.id = ?1"),
        [id],
        to_volunteer,
    )?;
    complete(conn, volunteer)
}

/// The application, if the user has `volunteer.view` on its event (`not_found`, then
/// `forbidden`).
pub fn find_visible(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<Volunteer> {
    let volunteer = find(conn, id)?;
    deny_unless_viewer(conn, ctx, &volunteer.event_id)?;
    Ok(volunteer)
}

/// The application, if the user has `volunteering.manage` on its event (`not_found`, then
/// `forbidden`).
pub fn find_managed(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<Volunteer> {
    let volunteer = find(conn, id)?;
    deny_unless_manager(conn, ctx, &volunteer.event_id)?;
    Ok(volunteer)
}

/// Every application of an event, by name (overview).
pub fn of_event(conn: &Connection, event_id: &str) -> AppResult<Vec<Volunteer>> {
    all(
        conn,
        &format!("{SELECT} WHERE vo.event_id = ?1 ORDER BY vo.name COLLATE NOCASE, vo.id"),
        [event_id],
        to_volunteer,
    )?
    .into_iter()
    .map(|volunteer| complete(conn, volunteer))
    .collect()
}

/// `payload` of `create_volunteer` / `update_volunteer`.
pub struct VolunteerInput {
    pub event_id: String,
    pub name: String,
    pub email: Option<String>,
    pub phone: Option<String>,
    pub skills: Vec<String>,
    pub team_ids: Vec<String>,
    pub availabilities: Vec<DbPeriod>,
    pub message: String,
    pub notes: String,
    /// `None` = unchanged (update without `status`).
    pub status: Option<String>,
}

impl VolunteerInput {
    /// `status` must be one of the statuses (`invalid_params`, checked first; default `accepted`
    /// on create). Violations, in this order: `name`, `event_id` (required; unknown →
    /// `validators.not_found`; update: another event → `validators.cannot_change`), `email`,
    /// `phone`, `skills`, `team_ids` (teams of the event), `availabilities`. On create, an
    /// existing event the user cannot manage → `forbidden`.
    pub fn from_payload(
        conn: &Connection,
        ctx: &Ctx,
        payload: &Value,
        current: Option<&Volunteer>,
    ) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let status = if payload.has("status") {
            Some(payload.one_of("status", &STATUSES, None)?)
        } else if current.is_some() {
            None
        } else {
            Some("accepted".to_string())
        };
        let mut violations = Vec::new();
        let v = &mut violations;
        let name = required_text(&payload, "name", v, None)?;
        let event_id = required_id(&payload, "event_id", v)?;
        let mut event_ok = false;
        if !event_id.is_empty() {
            match current {
                Some(volunteer) if volunteer.event_id != event_id => {
                    v.push(Violation::new("event_id", "validators.cannot_change"));
                }
                Some(_) => event_ok = true,
                None if exists(conn, "SELECT 1 FROM events WHERE id = ?1", [&event_id])? => {
                    deny_unless_manager(conn, ctx, &event_id)?;
                    event_ok = true;
                }
                None => v.push(Violation::new("event_id", "validators.not_found")),
            }
        }
        let email = nullable_text(&payload, "email", v)?;
        validate_email("email", email.as_deref(), v);
        let phone = nullable_text(&payload, "phone", v)?;
        let skills = string_set(&payload, "skills", v, true)?;
        let team_ids = string_set(&payload, "team_ids", v, false)?;
        let event = event_ok.then_some(event_id.as_str());
        check_event_teams(conn, event, &team_ids, "team_ids", v)?;
        let periods = availabilities(&payload, "availabilities", v)?;
        collect(violations)?;
        Ok(VolunteerInput {
            name,
            email,
            phone,
            skills,
            team_ids,
            availabilities: periods,
            message: free_text(&payload, "message")?,
            notes: free_text(&payload, "notes")?,
            status,
            event_id,
        })
    }
}

/// `create_volunteer` (V-07, BR-V-08): no account needed; when the e-mail matches
/// (case-insensitively) an account that has no application on this event yet (first by id), the
/// volunteer is attached to that account.
pub fn create(conn: &Connection, ctx: &Ctx, input: VolunteerInput) -> AppResult<Volunteer> {
    let id = new_id();
    let tx = conn.unchecked_transaction()?;
    let user_id: Option<String> = match &input.email {
        Some(email) => tx
            .query_row(
                "SELECT u.id FROM users u
                 WHERE u.email = ?1 COLLATE NOCASE
                   AND NOT EXISTS (SELECT 1 FROM volunteers x WHERE x.event_id = ?2 AND x.user_id = u.id)
                 ORDER BY u.id LIMIT 1",
                [email, &input.event_id],
                |r| r.get(0),
            )
            .optional()?,
        None => None,
    };
    tx.execute(
        "INSERT INTO volunteers (id, event_id, user_id, name, email, phone, skills, message, notes,
             status, created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?11)",
        params![
            id,
            input.event_id,
            user_id,
            input.name,
            input.email,
            input.phone,
            string_list_json(&input.skills),
            input.message,
            input.notes,
            input.status.as_deref().unwrap_or("accepted"),
            format_db_datetime(&ctx.now)
        ],
    )?;
    write_volunteer_lists(&tx, &id, &input.team_ids, &input.availabilities)?;
    tx.commit()?;
    find(conn, &id)
}

/// `update_volunteer`: PUT semantics, `user_id` never changes, a new `status` applies BR-V-13.
pub fn update(
    conn: &Connection,
    ctx: &Ctx,
    volunteer: &Volunteer,
    input: VolunteerInput,
) -> AppResult<Volunteer> {
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "UPDATE volunteers SET name = ?1, email = ?2, phone = ?3, skills = ?4, message = ?5,
             notes = ?6, updated_at = ?7
         WHERE id = ?8",
        params![
            input.name,
            input.email,
            input.phone,
            string_list_json(&input.skills),
            input.message,
            input.notes,
            format_db_datetime(&ctx.now),
            volunteer.id
        ],
    )?;
    write_volunteer_lists(&tx, &volunteer.id, &input.team_ids, &input.availabilities)?;
    if let Some(status) = input.status.filter(|s| *s != volunteer.status) {
        change_volunteer_status(&tx, &volunteer.id, &status, &ctx.now)?;
    }
    tx.commit()?;
    find(conn, &volunteer.id)
}

/// `set_volunteer_status` (V-08, BR-V-13): same status → no-op.
pub fn set_status(
    conn: &Connection,
    ctx: &Ctx,
    volunteer: &Volunteer,
    status: &str,
) -> AppResult<Volunteer> {
    if status != volunteer.status {
        let tx = conn.unchecked_transaction()?;
        change_volunteer_status(&tx, &volunteer.id, status, &ctx.now)?;
        tx.commit()?;
    }
    find(conn, &volunteer.id)
}

/// `delete_volunteer` (BR-V-16): refused while one of its assignments is checked in; else the
/// other assignments are released (BR-V-11 promotions) and the application deleted with its
/// preferences and availabilities (cascade).
pub fn delete(conn: &Connection, ctx: &Ctx, volunteer: &Volunteer) -> AppResult<()> {
    let checked_in = count(
        conn,
        "SELECT COUNT(*) FROM volunteer_assignments
         WHERE volunteer_id = ?1 AND checked_in_at IS NOT NULL",
        [&volunteer.id],
    )?;
    if checked_in > 0 {
        return Err(AppError::has_dependents(vec![DeleteBlocker::new(
            DependentKind::VolunteerAssignment,
            checked_in,
        )]));
    }
    let tx = conn.unchecked_transaction()?;
    release_assignments(&tx, &volunteer.id, &ctx.now)?;
    tx.execute("DELETE FROM volunteers WHERE id = ?1", [&volunteer.id])?;
    tx.commit()?;
    Ok(())
}
