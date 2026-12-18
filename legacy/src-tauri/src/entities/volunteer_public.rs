//! Volunteers' side (V-06, V-10, V-15, docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.8): port
//! of `src/lib/backend/commands/volunteer-public.ts`. The public registration form, "Mon
//! bénévolat", self sign-up and withdrawals. A volunteer acts on **their own** application
//! (`volunteers.user_id` = current user) without any permission; in the local targets the
//! current user is the local administrator (D-4).

use rusqlite::{params, Connection, OptionalExtension, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::public::{self, PublicEventSummary};
use crate::entities::volunteer_assignments::{self, VolunteerAssignment};
use crate::entities::volunteer_common::{
    availabilities, change_volunteer_status, check_event_teams, confirmed_count, free_text,
    has_confirmed_overlap, insert_assignment, is_available, remove_assignment, string_set, to_db,
    write_volunteer_lists, FillStatus,
};
use crate::entities::volunteer_posts::{parse_string_list, string_list_json};
use crate::entities::volunteer_shifts::{self, VolunteerShift};
use crate::entities::volunteers::{
    self, declared_availabilities, preferred_teams, VolunteerAvailability,
};
use crate::error::{AppError, AppResult};
use crate::models::{DateTimeString, Id, Ref};
use crate::sql::{all, api_datetime, format_db_datetime, new_id, nullable_api_datetime, one};
use crate::validation::{collect, nullable_text, required_text};

/// A team shown on the public registration form.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicVolunteerTeam {
    pub id: Id,
    pub name: String,
    pub description: String,
    pub color: Option<String>,
}

/// `get_volunteer_registration` (public form, V-06).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerRegistrationPage {
    pub event: PublicEventSummary,
    /// `allow_volunteer_registration` of the event.
    pub is_open: bool,
    pub teams: Vec<PublicVolunteerTeam>,
    /// Status of the context user's application, `None` when none (or anonymous).
    pub application_status: Option<String>,
}

/// The current user's application (`notes` are internal and never sent).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct MyVolunteerApplication {
    pub id: Id,
    pub event_id: Id,
    pub name: String,
    pub email: Option<String>,
    pub phone: Option<String>,
    pub skills: Vec<String>,
    pub message: String,
    pub status: String,
    pub team_ids: Vec<Id>,
    pub teams: Vec<Ref>,
    pub availabilities: Vec<VolunteerAvailability>,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

/// One of the current user's assignments (V-15).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct MyVolunteerAssignment {
    pub id: Id,
    pub shift_id: Id,
    pub status: String,
    pub checked_in_at: Option<DateTimeString>,
    pub checked_out_at: Option<DateTimeString>,
    pub no_show: bool,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub post_name: String,
    pub post_instructions: String,
    pub team_name: String,
    pub booth_label: Option<String>,
    /// BR-V-11: not checked in yet.
    pub can_withdraw: bool,
}

/// A shift open to self sign-up (V-10) the current user is not on.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct OpenVolunteerShift {
    pub id: Id,
    pub post_id: Id,
    pub post_name: String,
    pub post_instructions: String,
    pub required_skills: Vec<String>,
    pub team_id: Id,
    pub team_name: String,
    pub team_color: Option<String>,
    pub booth_label: Option<String>,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub capacity: i64,
    pub confirmed_count: i64,
    pub waitlisted_count: i64,
    pub fill_status: FillStatus,
    /// Overlaps one of the user's confirmed assignments (sign-up refused, BR-V-09 rule 4).
    pub overlaps: bool,
    /// Inside one of the declared availabilities (or none declared, BR-V-05).
    pub available: bool,
}

/// `get_my_volunteering` ("Mon bénévolat", V-15).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct MyVolunteering {
    pub event: PublicEventSummary,
    pub allow_volunteer_registration: bool,
    pub application: Option<MyVolunteerApplication>,
    pub assignments: Vec<MyVolunteerAssignment>,
    /// Only when the application is accepted, else `[]`.
    pub open_shifts: Vec<OpenVolunteerShift>,
    pub planned_minutes: i64,
    pub worked_minutes: i64,
}

fn allows_registration(conn: &Connection, event_id: &str) -> AppResult<bool> {
    one(
        conn,
        "SELECT allow_volunteer_registration FROM events WHERE id = ?1",
        [event_id],
        |r| r.get(0),
    )
}

fn to_application(row: &Row) -> rusqlite::Result<MyVolunteerApplication> {
    Ok(MyVolunteerApplication {
        id: row.get("id")?,
        event_id: row.get("event_id")?,
        name: row.get("name")?,
        email: row.get("email")?,
        phone: row.get("phone")?,
        skills: parse_string_list(&row.get::<_, String>("skills")?),
        message: row.get("message")?,
        status: row.get("status")?,
        team_ids: Vec::new(),
        teams: Vec::new(),
        availabilities: Vec::new(),
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

fn complete(
    conn: &Connection,
    mut application: MyVolunteerApplication,
) -> AppResult<MyVolunteerApplication> {
    application.teams = preferred_teams(conn, &application.id)?;
    application.team_ids = application.teams.iter().map(|t| t.id.clone()).collect();
    application.availabilities = declared_availabilities(conn, &application.id)?;
    Ok(application)
}

const APPLICATION_SELECT: &str = "SELECT id, event_id, name, email, phone, skills, message, status,
        created_at, updated_at
    FROM volunteers";

/// The application of a user on an event, if any.
fn application_of(
    conn: &Connection,
    event_id: &str,
    user_id: Option<&str>,
) -> AppResult<Option<MyVolunteerApplication>> {
    let Some(user_id) = user_id else {
        return Ok(None);
    };
    let row = conn
        .query_row(
            &format!("{APPLICATION_SELECT} WHERE event_id = ?1 AND user_id = ?2"),
            [event_id, user_id],
            to_application,
        )
        .optional()?;
    row.map(|application| complete(conn, application))
        .transpose()
}

fn find_application(conn: &Connection, id: &str) -> AppResult<MyVolunteerApplication> {
    let application = one(
        conn,
        &format!("{APPLICATION_SELECT} WHERE id = ?1"),
        [id],
        to_application,
    )?;
    complete(conn, application)
}

// ---------------------------------------------------------------------------------------------
// Public registration (V-06, BR-V-06, BR-V-07)

/// `get_volunteer_registration(slug)`: `not_found` for an unknown or unpublished slug.
pub fn registration_page(
    conn: &Connection,
    ctx: &Ctx,
    slug: &str,
) -> AppResult<VolunteerRegistrationPage> {
    let event = public::published_event_by_slug(conn, slug)?;
    let user_id = ctx.user.as_ref().map(|u| u.id.as_str());
    let application = application_of(conn, &event.id, user_id)?;
    let teams = all(
        conn,
        "SELECT id, name, description, color FROM volunteer_teams WHERE event_id = ?1
         ORDER BY name COLLATE NOCASE, id",
        [&event.id],
        |r| {
            Ok(PublicVolunteerTeam {
                id: r.get("id")?,
                name: r.get("name")?,
                description: r.get("description")?,
                color: r.get("color")?,
            })
        },
    )?;
    Ok(VolunteerRegistrationPage {
        is_open: allows_registration(conn, &event.id)?,
        event,
        teams,
        application_status: application.map(|a| a.status),
    })
}

/// `register_volunteer` (BR-V-06, BR-V-07): `not_found` (unknown or unpublished event) →
/// `conflict` `event.error.cannot_register_volunteer` (registration closed) → `conflict`
/// `errors.volunteer_already_registered` (the context user already applied) → validation
/// (`email` like `register_attendee`, then `name`, `phone`, `skills`, `team_ids`,
/// `availabilities`) → one transaction (account creation for an unknown e-mail, application
/// `pending`).
pub fn register(
    conn: &Connection,
    ctx: &Ctx,
    event_id: &str,
    payload: &Value,
    locale: Option<&str>,
) -> AppResult<MyVolunteerApplication> {
    let payload = Args::object_param("payload", payload)?;
    let event = public::published_event(conn, event_id)?;
    if !allows_registration(conn, &event.id)? {
        return Err(AppError::conflict("event.error.cannot_register_volunteer"));
    }
    let user_id = ctx.user.as_ref().map(|u| u.id.as_str());
    if application_of(conn, &event.id, user_id)?.is_some() {
        return Err(AppError::conflict("errors.volunteer_already_registered"));
    }
    let mut violations = Vec::new();
    let v = &mut violations;
    let submitter = public::submitter(conn, ctx, &payload, v)?;
    let name = required_text(&payload, "name", v, None)?;
    let phone = nullable_text(&payload, "phone", v)?;
    let skills = string_set(&payload, "skills", v, true)?;
    let team_ids = string_set(&payload, "team_ids", v, false)?;
    check_event_teams(conn, Some(&event.id), &team_ids, "team_ids", v)?;
    let periods = availabilities(&payload, "availabilities", v)?;
    let message = free_text(&payload, "message")?;
    collect(violations)?;
    let submitter = submitter.ok_or_else(AppError::internal)?;

    let id = new_id();
    let tx = conn.unchecked_transaction()?;
    let email = submitter.email().to_string();
    let user_id = submitter.user_id(&tx, ctx, locale)?;
    tx.execute(
        "INSERT INTO volunteers (id, event_id, user_id, name, email, phone, skills, message, notes,
             status, created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, '', 'pending', ?9, ?9)",
        params![
            id,
            event.id,
            user_id,
            name,
            email,
            phone,
            string_list_json(&skills),
            message,
            format_db_datetime(&ctx.now)
        ],
    )?;
    write_volunteer_lists(&tx, &id, &team_ids, &periods)?;
    tx.commit()?;
    find_application(conn, &id)
}

// ---------------------------------------------------------------------------------------------
// "Mon bénévolat" (V-15)

/// `get_my_volunteering(slug)`: `not_found` for an unknown or unpublished slug; `application`
/// `None` (and everything else empty) when the user has not applied.
pub fn my_volunteering(conn: &Connection, ctx: &Ctx, slug: &str) -> AppResult<MyVolunteering> {
    let user = ctx.user()?;
    let event = public::published_event_by_slug(conn, slug)?;
    let mut result = MyVolunteering {
        allow_volunteer_registration: allows_registration(conn, &event.id)?,
        application: application_of(conn, &event.id, Some(&user.id))?,
        event,
        assignments: Vec::new(),
        open_shifts: Vec::new(),
        planned_minutes: 0,
        worked_minutes: 0,
    };
    let Some(application) = &result.application else {
        return Ok(result);
    };
    let figures = all(
        conn,
        &format!(
            "{} WHERE a.volunteer_id = ?1",
            volunteer_assignments::SELECT
        ),
        [&application.id],
        volunteer_assignments::to_assignment,
    )?;
    result.planned_minutes = figures.iter().map(|a| a.planned_minutes).sum();
    result.worked_minutes = figures.iter().map(|a| a.worked_minutes).sum();
    let shifts = volunteer_shifts::of_event(conn, &result.event.id)?;
    result.assignments = all(
        conn,
        "SELECT a.id, a.shift_id, a.status, a.checked_in_at, a.checked_out_at, a.no_show,
                vs.starts_at, vs.ends_at, vp.name AS post_name, vp.instructions AS post_instructions,
                vt.name AS team_name
         FROM volunteer_assignments a JOIN volunteer_shifts vs ON vs.id = a.shift_id
              JOIN volunteer_posts vp ON vp.id = vs.post_id JOIN volunteer_teams vt ON vt.id = vp.team_id
         WHERE a.volunteer_id = ?1
         ORDER BY vs.starts_at, vp.name COLLATE NOCASE, a.id",
        [&application.id],
        |r| {
            let shift_id: String = r.get("shift_id")?;
            let checked_in_at: Option<String> = r.get("checked_in_at")?;
            Ok(MyVolunteerAssignment {
                id: r.get("id")?,
                booth_label: shifts
                    .iter()
                    .find(|s| s.id == shift_id)
                    .and_then(|s| s.booth_label.clone()),
                shift_id,
                status: r.get("status")?,
                can_withdraw: checked_in_at.is_none(),
                checked_in_at: nullable_api_datetime(checked_in_at),
                checked_out_at: nullable_api_datetime(r.get("checked_out_at")?),
                no_show: r.get("no_show")?,
                starts_at: api_datetime(r, "starts_at")?,
                ends_at: api_datetime(r, "ends_at")?,
                post_name: r.get("post_name")?,
                post_instructions: r.get("post_instructions")?,
                team_name: r.get("team_name")?,
            })
        },
    )?;
    if application.status != "accepted" {
        return Ok(result);
    }
    let mut open_shifts = Vec::new();
    for shift in shifts {
        if !shift.is_open || result.assignments.iter().any(|a| a.shift_id == shift.id) {
            continue;
        }
        open_shifts.push(open_shift(conn, &application.id, shift)?);
    }
    result.open_shifts = open_shifts;
    Ok(result)
}

/// A shift as offered to the volunteer `volunteer_id` (overlap and availability checks).
fn open_shift(
    conn: &Connection,
    volunteer_id: &str,
    shift: VolunteerShift,
) -> AppResult<OpenVolunteerShift> {
    let (post_instructions, required_skills): (String, String) = one(
        conn,
        "SELECT instructions, required_skills FROM volunteer_posts WHERE id = ?1",
        [&shift.post_id],
        |r| Ok((r.get(0)?, r.get(1)?)),
    )?;
    let (starts_at, ends_at) = (to_db(&shift.starts_at), to_db(&shift.ends_at));
    Ok(OpenVolunteerShift {
        overlaps: has_confirmed_overlap(conn, volunteer_id, &shift.id, &starts_at, &ends_at)?,
        available: is_available(conn, volunteer_id, &starts_at, &ends_at)?,
        id: shift.id,
        post_id: shift.post_id,
        post_name: shift.post_name,
        post_instructions,
        required_skills: parse_string_list(&required_skills),
        team_id: shift.team_id,
        team_name: shift.team_name,
        team_color: shift.team_color,
        booth_label: shift.booth_label,
        starts_at: shift.starts_at,
        ends_at: shift.ends_at,
        capacity: shift.capacity,
        confirmed_count: shift.confirmed_count,
        waitlisted_count: shift.waitlisted_count,
        fill_status: shift.fill_status,
    })
}

/// `sign_up_volunteer_shift` (BR-V-10): `not_found` (shift; then no application of the user on
/// its event) → `conflict` `errors.volunteer_not_accepted` → `errors.volunteer_shift_closed` →
/// `errors.volunteer_already_assigned` → `errors.volunteer_overlap` →
/// `errors.volunteer_unavailable` (never forced); a full shift gives a `waitlisted` assignment.
pub fn sign_up(conn: &Connection, ctx: &Ctx, shift_id: &str) -> AppResult<VolunteerAssignment> {
    let user = ctx.user()?;
    let shift = volunteer_shifts::find(conn, shift_id)?;
    let (volunteer_id, status): (String, String) = conn
        .query_row(
            "SELECT id, status FROM volunteers WHERE event_id = ?1 AND user_id = ?2",
            [&shift.event_id, &user.id],
            |r| Ok((r.get(0)?, r.get(1)?)),
        )
        .optional()?
        .ok_or_else(AppError::not_found)?;
    let (starts_at, ends_at) = (to_db(&shift.starts_at), to_db(&shift.ends_at));
    if status != "accepted" {
        return Err(AppError::conflict("errors.volunteer_not_accepted"));
    }
    if !shift.is_open {
        return Err(AppError::conflict("errors.volunteer_shift_closed"));
    }
    if volunteer_assignments::is_on_shift(conn, &shift.id, &volunteer_id)? {
        return Err(AppError::conflict("errors.volunteer_already_assigned"));
    }
    if has_confirmed_overlap(conn, &volunteer_id, &shift.id, &starts_at, &ends_at)? {
        return Err(AppError::conflict("errors.volunteer_overlap"));
    }
    if !is_available(conn, &volunteer_id, &starts_at, &ends_at)? {
        return Err(AppError::conflict("errors.volunteer_unavailable"));
    }
    let status = if confirmed_count(conn, &shift.id)? >= shift.capacity {
        "waitlisted"
    } else {
        "confirmed"
    };
    let id = insert_assignment(conn, &shift.id, &volunteer_id, status, &ctx.now)?;
    volunteer_assignments::find(conn, &id)
}

/// `withdraw_volunteer_shift` (BR-V-11 by the volunteer): `not_found` → `forbidden` (not their
/// assignment, admins included) → `conflict` `errors.volunteer_already_checked_in` → deleted,
/// the waiting list promoted.
pub fn withdraw_shift(conn: &Connection, ctx: &Ctx, assignment_id: &str) -> AppResult<()> {
    let user = ctx.user()?;
    let (assignment, owners) = volunteer_assignments::find_with_owners(conn, assignment_id)?;
    if owners.volunteer_user_id.as_deref() != Some(user.id.as_str()) {
        return Err(AppError::forbidden());
    }
    if assignment.checked_in_at.is_some() {
        return Err(AppError::conflict("errors.volunteer_already_checked_in"));
    }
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

/// `withdraw_volunteer_application` (BR-V-13 by the volunteer): `not_found` → `forbidden` (not
/// their application, admins included) → `conflict` `errors.volunteer_application_closed`
/// (already `rejected` or `withdrawn`) → `withdrawn`, the assignments that are not checked in
/// deleted (waiting lists promoted).
pub fn withdraw_application(
    conn: &Connection,
    ctx: &Ctx,
    volunteer_id: &str,
) -> AppResult<MyVolunteerApplication> {
    let user = ctx.user()?;
    let volunteer = volunteers::find(conn, volunteer_id)?;
    if volunteer.user_id.as_deref() != Some(user.id.as_str()) {
        return Err(AppError::forbidden());
    }
    if volunteer.status == "rejected" || volunteer.status == "withdrawn" {
        return Err(AppError::conflict("errors.volunteer_application_closed"));
    }
    let tx = conn.unchecked_transaction()?;
    change_volunteer_status(&tx, &volunteer.id, "withdrawn", &ctx.now)?;
    tx.commit()?;
    find_application(conn, &volunteer.id)
}
