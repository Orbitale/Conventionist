//! Volunteer management (docs/VOLUNTEERS.md, contract docs/COMMANDS.md §12.1): helpers shared by
//! the volunteer entities, port of `src/lib/backend/commands/volunteer-common.ts`. Permission
//! subjects (C.2), payload normalisation (BR-V-02, BR-V-04, BR-V-05), fill rates (BR-V-15), hours
//! (BR-V-14), and the assignment rules: overlap, availability, waiting-list promotion (BR-V-11)
//! and release (BR-V-13).

use chrono::NaiveDateTime;
use rusqlite::{params, Connection, OptionalExtension};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::events;
use crate::entities::users::CurrentUser;
use crate::error::{AppError, AppResult, Violation};
use crate::permissions::{deny_unless_granted, is_granted, Permission, Subject};
use crate::sql::{all, api_to_db_datetime, count, exists, format_db_datetime, new_id};
use crate::validation::{js_trim, MAX_STRING_LENGTH};

/// The statuses of an application (V-08), in the order of the TS `VOLUNTEER_STATUSES`.
pub const STATUSES: [&str; 4] = ["pending", "accepted", "rejected", "withdrawn"];

/// Most items of a string set (BR-V-04).
pub const MAX_LIST_ITEMS: usize = 50;

// ---------------------------------------------------------------------------------------------
// Permission subjects (C.2)

/// Leads of one team, by user id.
pub fn team_lead_ids(conn: &Connection, team_id: &str) -> AppResult<Vec<String>> {
    all(
        conn,
        "SELECT user_id FROM volunteer_team_leads WHERE team_id = ?1 ORDER BY user_id",
        [team_id],
        |r| r.get(0),
    )
}

/// Leads of every team of an event, by user id.
fn event_lead_ids(conn: &Connection, event_id: &str) -> AppResult<Vec<String>> {
    all(
        conn,
        "SELECT DISTINCT l.user_id FROM volunteer_team_leads l
              JOIN volunteer_teams t ON t.id = l.team_id
         WHERE t.event_id = ?1 ORDER BY l.user_id",
        [event_id],
        |r| r.get(0),
    )
}

/// `volunteering.manage`: the event's creators.
fn manage_subject(conn: &Connection, event_id: &str) -> AppResult<Subject> {
    Ok(Subject::creators(&events::creator_ids(conn, event_id)?))
}

/// `forbidden` unless the user has `volunteering.manage` on the event (teams, applications).
pub fn deny_unless_manager(conn: &Connection, ctx: &Ctx, event_id: &str) -> AppResult<()> {
    let subject = manage_subject(conn, event_id)?;
    deny_unless_granted(ctx, Permission::VolunteeringManage, Some(&subject))?;
    Ok(())
}

/// `volunteering.manage` on the event, as a boolean (overview).
pub fn can_manage(conn: &Connection, user: &CurrentUser, event_id: &str) -> AppResult<bool> {
    let subject = manage_subject(conn, event_id)?;
    Ok(is_granted(
        Some(user),
        Permission::VolunteeringManage,
        Some(&subject),
    ))
}

/// `forbidden` unless the user has `volunteer_team.manage` on the team: the event's creators +
/// the team's leads (posts, shifts, assignments, attendance).
pub fn deny_unless_team_manager(
    conn: &Connection,
    ctx: &Ctx,
    event_id: &str,
    team_id: &str,
) -> AppResult<()> {
    let mut ids = events::creator_ids(conn, event_id)?;
    ids.extend(team_lead_ids(conn, team_id)?);
    deny_unless_granted(
        ctx,
        Permission::VolunteerTeamManage,
        Some(&Subject::creators(&ids)),
    )?;
    Ok(())
}

/// `forbidden` unless the user has `volunteer.view` on the event: its creators + the leads of
/// every team of the event (every read of the module).
pub fn deny_unless_viewer(conn: &Connection, ctx: &Ctx, event_id: &str) -> AppResult<()> {
    let mut ids = events::creator_ids(conn, event_id)?;
    ids.extend(event_lead_ids(conn, event_id)?);
    deny_unless_granted(
        ctx,
        Permission::VolunteerView,
        Some(&Subject::creators(&ids)),
    )?;
    Ok(())
}

// ---------------------------------------------------------------------------------------------
// Payload normalisation

/// BR-V-04 string set (`skills`, `required_skills`, `team_ids`): missing/`null` → `[]`; not an
/// array of strings → `invalid_params`; items trimmed, empty ones dropped, duplicates dropped (the
/// first spelling is kept; case-insensitive when `ignore_case`). Then, at most one violation
/// each, in this order: an item longer than 255 → `validators.too_long` `{max: 255}`; more than
/// 50 items → `validators.too_many` `{max: 50}`.
pub fn string_set(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
    ignore_case: bool,
) -> AppResult<Vec<String>> {
    if matches!(payload.value(field), None | Some(Value::Null)) {
        return Ok(Vec::new());
    }
    let mut keys: Vec<String> = Vec::new();
    let mut result: Vec<String> = Vec::new();
    for raw in payload.string_list(field, None)? {
        let item = js_trim(&raw);
        let key = if ignore_case {
            item.to_lowercase()
        } else {
            item.to_string()
        };
        if item.is_empty() || keys.contains(&key) {
            continue;
        }
        keys.push(key);
        result.push(item.to_string());
    }
    if result
        .iter()
        .any(|item| item.encode_utf16().count() > MAX_STRING_LENGTH)
    {
        violations.push(
            Violation::new(field, "validators.too_long").with_param("max", MAX_STRING_LENGTH),
        );
    }
    if result.len() > MAX_LIST_ITEMS {
        violations
            .push(Violation::new(field, "validators.too_many").with_param("max", MAX_LIST_ITEMS));
    }
    Ok(result)
}

/// A declared availability, as stored (DB datetimes).
#[derive(Debug, Clone, PartialEq, Eq, PartialOrd, Ord)]
pub struct DbPeriod {
    pub starts_at: String,
    pub ends_at: String,
}

/// BR-V-05: `availabilities` = list of `{ starts_at, ends_at }` objects. Missing/`null` → `[]`;
/// not an array of objects → `invalid_params`. An item whose dates are missing, not strings,
/// unparsable, or with `starts_at >= ends_at` gives ONE violation `validators.availability_invalid`
/// on the field (whatever the number of bad items). Sorted by `starts_at`, `ends_at`; exact
/// duplicates dropped.
pub fn availabilities(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<Vec<DbPeriod>> {
    if matches!(payload.value(field), None | Some(Value::Null)) {
        return Ok(Vec::new());
    }
    let items = payload.optional_object_list(field)?.unwrap_or_default();
    let mut result: Vec<DbPeriod> = Vec::new();
    let mut valid = true;
    for item in &items {
        let parse = |key: &str| match item.value(key) {
            Some(Value::String(s)) => api_to_db_datetime(js_trim(s)),
            _ => None,
        };
        match (parse("starts_at"), parse("ends_at")) {
            (Some(starts_at), Some(ends_at)) if starts_at < ends_at => {
                let period = DbPeriod { starts_at, ends_at };
                if !result.contains(&period) {
                    result.push(period);
                }
            }
            _ => valid = false,
        }
    }
    if !valid {
        violations.push(Violation::new(field, "validators.availability_invalid"));
    }
    result.sort();
    Ok(result)
}

/// BR-V-04: `null`/missing/blank → `None`; `#rrggbb` (any case, stored lowercase); else
/// `validators.color_invalid`.
pub fn color(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<Option<String>> {
    let value = payload.optional_string(field)?.unwrap_or_default();
    let value = js_trim(&value);
    if value.is_empty() {
        return Ok(None);
    }
    let valid = value.len() == 7
        && value.starts_with('#')
        && value[1..].chars().all(|c| c.is_ascii_hexdigit());
    if !valid {
        violations.push(Violation::new(field, "validators.color_invalid"));
        return Ok(None);
    }
    Ok(Some(value.to_ascii_lowercase()))
}

/// Integer ≥ 0 (BR-V-02): missing → `fallback`; `null` → `None` when `nullable`; a JSON number
/// that is not an integer ≥ 0 → `validators.integer_invalid` (and `fallback`); any other JSON
/// type → `invalid_params` (message without the `payload.` prefix, like the TS helper).
pub fn non_negative_integer(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
    fallback: Option<i64>,
    nullable: bool,
) -> AppResult<Option<i64>> {
    const MAX_SAFE: f64 = 9_007_199_254_740_991.0;
    match payload.value(field) {
        None => Ok(fallback),
        Some(Value::Null) if nullable => Ok(None),
        Some(Value::Number(number)) => match number.as_f64() {
            Some(f) if f.fract() == 0.0 && f.abs() <= MAX_SAFE && f >= 0.0 => Ok(Some(f as i64)),
            _ => {
                violations.push(Violation::new(field, "validators.integer_invalid"));
                Ok(fallback)
            }
        },
        Some(_) => Err(AppError::invalid_params(format!(
            "Invalid argument `{field}`: expected an integer"
        ))),
    }
}

/// Free text (`""` allowed, trimmed, never `NULL`): `description`, `instructions`, `message`,
/// `notes`.
pub fn free_text(payload: &Args, field: &str) -> AppResult<String> {
    let value = payload.optional_string(field)?.unwrap_or_default();
    Ok(js_trim(&value).to_string())
}

/// BR-V-04: the `team_ids` must be teams of the event (`None`: unknown event, so none is);
/// otherwise one violation `validators.not_found` on the field.
pub fn check_event_teams(
    conn: &Connection,
    event_id: Option<&str>,
    team_ids: &[String],
    field: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<()> {
    for team_id in team_ids {
        let known = match event_id {
            Some(event_id) => exists(
                conn,
                "SELECT 1 FROM volunteer_teams WHERE id = ?1 AND event_id = ?2",
                [team_id, event_id],
            )?,
            None => false,
        };
        if !known {
            violations.push(Violation::new(field, "validators.not_found"));
            break;
        }
    }
    Ok(())
}

// ---------------------------------------------------------------------------------------------
// Hours (BR-V-14) and fill rates (BR-V-15)

/// Whole minutes from `start` to `end` (wall clock, DB or API form), floored, never negative.
pub fn minutes_between(start: &str, end: &str) -> i64 {
    let parse = |value: &str| crate::sql::parse_api_datetime(value);
    match (parse(start), parse(end)) {
        (Some(start), Some(end)) => (end - start).num_seconds().div_euclid(60).max(0),
        _ => 0,
    }
}

/// BR-V-02: `max_volunteers ?? min_volunteers`.
pub fn capacity_of(min: i64, max: Option<i64>) -> i64 {
    max.unwrap_or(min)
}

/// BR-V-15 fill status of a shift.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum FillStatus {
    Understaffed,
    Ok,
    Full,
}

/// `understaffed` when `confirmed < min`, else `full` when `confirmed >= capacity`, else `ok`.
pub fn fill_status(min: i64, capacity: i64, confirmed: i64) -> FillStatus {
    if confirmed < min {
        FillStatus::Understaffed
    } else if confirmed >= capacity {
        FillStatus::Full
    } else {
        FillStatus::Ok
    }
}

/// API (`T`) or DB datetime → DB form, to compare with stored values.
pub fn to_db(value: &str) -> String {
    value.replacen('T', " ", 1)
}

// ---------------------------------------------------------------------------------------------
// Assignments (BR-V-09, BR-V-11, BR-V-13)

/// BR-V-09 rule 4: the volunteer has a **confirmed** assignment on another shift overlapping
/// `[starts_at, ends_at)` (DB datetimes; adjacent shifts do not overlap).
pub fn has_confirmed_overlap(
    conn: &Connection,
    volunteer_id: &str,
    shift_id: &str,
    starts_at: &str,
    ends_at: &str,
) -> AppResult<bool> {
    exists(
        conn,
        "SELECT 1 FROM volunteer_assignments a JOIN volunteer_shifts vs ON vs.id = a.shift_id
         WHERE a.volunteer_id = ?1 AND a.status = 'confirmed' AND a.shift_id <> ?2
           AND vs.starts_at < ?3 AND vs.ends_at > ?4",
        params![volunteer_id, shift_id, ends_at, starts_at],
    )
}

/// BR-V-09 rule 6: no availability declared, or `[starts_at, ends_at]` (DB datetimes) inside ONE
/// of them.
pub fn is_available(
    conn: &Connection,
    volunteer_id: &str,
    starts_at: &str,
    ends_at: &str,
) -> AppResult<bool> {
    let declared = count(
        conn,
        "SELECT COUNT(*) FROM volunteer_availabilities WHERE volunteer_id = ?1",
        [volunteer_id],
    )?;
    Ok(declared == 0
        || exists(
            conn,
            "SELECT 1 FROM volunteer_availabilities
             WHERE volunteer_id = ?1 AND starts_at <= ?2 AND ends_at >= ?3",
            [volunteer_id, starts_at, ends_at],
        )?)
}

/// Confirmed assignments of a shift.
pub fn confirmed_count(conn: &Connection, shift_id: &str) -> AppResult<i64> {
    count(
        conn,
        "SELECT COUNT(*) FROM volunteer_assignments WHERE shift_id = ?1 AND status = 'confirmed'",
        [shift_id],
    )
}

/// Inserts an assignment of the volunteer on the shift (`confirmed` or `waitlisted`).
pub fn insert_assignment(
    conn: &Connection,
    shift_id: &str,
    volunteer_id: &str,
    status: &str,
    now: &NaiveDateTime,
) -> AppResult<String> {
    let id = new_id();
    conn.execute(
        "INSERT INTO volunteer_assignments (id, shift_id, volunteer_id, status, created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?5)",
        params![id, shift_id, volunteer_id, status, format_db_datetime(now)],
    )?;
    Ok(id)
}

/// BR-V-11: after a confirmed assignment of the shift was removed, and only while the shift has
/// fewer confirmed assignments than its capacity, the first waitlisted assignment (by
/// `created_at`, then id) whose volunteer has no overlapping confirmed assignment becomes
/// confirmed. Runs inside the caller's transaction.
fn promote_from_waitlist(conn: &Connection, shift_id: &str, now: &NaiveDateTime) -> AppResult<()> {
    let shift = conn
        .query_row(
            "SELECT starts_at, ends_at, min_volunteers, max_volunteers FROM volunteer_shifts
             WHERE id = ?1",
            [shift_id],
            |r| {
                Ok((
                    r.get::<_, String>(0)?,
                    r.get::<_, String>(1)?,
                    r.get::<_, i64>(2)?,
                    r.get::<_, Option<i64>>(3)?,
                ))
            },
        )
        .optional()?;
    let Some((starts_at, ends_at, min, max)) = shift else {
        return Ok(());
    };
    if confirmed_count(conn, shift_id)? >= capacity_of(min, max) {
        return Ok(());
    }
    let waiting: Vec<(String, String)> = all(
        conn,
        "SELECT id, volunteer_id FROM volunteer_assignments
         WHERE shift_id = ?1 AND status = 'waitlisted' ORDER BY created_at, id",
        [shift_id],
        |r| Ok((r.get(0)?, r.get(1)?)),
    )?;
    for (id, volunteer_id) in waiting {
        if !has_confirmed_overlap(conn, &volunteer_id, shift_id, &starts_at, &ends_at)? {
            conn.execute(
                "UPDATE volunteer_assignments SET status = 'confirmed', updated_at = ?1
                 WHERE id = ?2",
                params![format_db_datetime(now), id],
            )?;
            return Ok(());
        }
    }
    Ok(())
}

/// Deletes an assignment and applies BR-V-11 when it was confirmed (inside the caller's
/// transaction).
pub fn remove_assignment(
    conn: &Connection,
    id: &str,
    shift_id: &str,
    confirmed: bool,
    now: &NaiveDateTime,
) -> AppResult<()> {
    conn.execute("DELETE FROM volunteer_assignments WHERE id = ?1", [id])?;
    if confirmed {
        promote_from_waitlist(conn, shift_id, now)?;
    }
    Ok(())
}

/// BR-V-13: the assignments of the volunteer that are not checked in are deleted (in
/// `created_at`, id order), each confirmed one promoting its waiting list.
pub fn release_assignments(
    conn: &Connection,
    volunteer_id: &str,
    now: &NaiveDateTime,
) -> AppResult<()> {
    let rows: Vec<(String, String, String)> = all(
        conn,
        "SELECT id, shift_id, status FROM volunteer_assignments
         WHERE volunteer_id = ?1 AND checked_in_at IS NULL ORDER BY created_at, id",
        [volunteer_id],
        |r| Ok((r.get(0)?, r.get(1)?, r.get(2)?)),
    )?;
    for (id, shift_id, status) in rows {
        remove_assignment(conn, &id, &shift_id, status == "confirmed", now)?;
    }
    Ok(())
}

/// Sets the status of an application, with the BR-V-13 effects (inside a transaction).
pub fn change_volunteer_status(
    conn: &Connection,
    volunteer_id: &str,
    status: &str,
    now: &NaiveDateTime,
) -> AppResult<()> {
    conn.execute(
        "UPDATE volunteers SET status = ?1, updated_at = ?2 WHERE id = ?3",
        params![status, format_db_datetime(now), volunteer_id],
    )?;
    if status == "rejected" || status == "withdrawn" {
        release_assignments(conn, volunteer_id, now)?;
    }
    Ok(())
}

/// Replaces the preferred teams and the availabilities of a volunteer (inside a transaction).
pub fn write_volunteer_lists(
    conn: &Connection,
    volunteer_id: &str,
    team_ids: &[String],
    periods: &[DbPeriod],
) -> AppResult<()> {
    conn.execute(
        "DELETE FROM volunteer_team_preferences WHERE volunteer_id = ?1",
        [volunteer_id],
    )?;
    for team_id in team_ids {
        conn.execute(
            "INSERT INTO volunteer_team_preferences (volunteer_id, team_id) VALUES (?1, ?2)",
            [volunteer_id, team_id],
        )?;
    }
    conn.execute(
        "DELETE FROM volunteer_availabilities WHERE volunteer_id = ?1",
        [volunteer_id],
    )?;
    for period in periods {
        conn.execute(
            "INSERT INTO volunteer_availabilities (id, volunteer_id, starts_at, ends_at)
             VALUES (?1, ?2, ?3, ?4)",
            params![new_id(), volunteer_id, period.starts_at, period.ends_at],
        )?;
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn minutes_and_fill_rates() {
        assert_eq!(
            minutes_between("2026-01-01 10:00:00", "2026-01-01 11:30:59"),
            90
        );
        assert_eq!(
            minutes_between("2026-01-01T10:00:00", "2026-01-01 09:00:00"),
            0
        );
        assert_eq!(minutes_between("nope", "2026-01-01 09:00:00"), 0);
        assert_eq!(capacity_of(2, None), 2);
        assert_eq!(capacity_of(2, Some(4)), 4);
        assert_eq!(fill_status(2, 4, 1), FillStatus::Understaffed);
        assert_eq!(fill_status(2, 4, 2), FillStatus::Ok);
        assert_eq!(fill_status(2, 4, 4), FillStatus::Full);
        assert_eq!(fill_status(0, 0, 0), FillStatus::Full);
    }

    #[test]
    fn normalises_payload_values() {
        let payload = json!({
            "skills": [" Cuisine ", "cuisine", "", "Accueil"],
            "ids": ["a", "A", "a"],
            "long": ["x".repeat(256)],
            "color": " #AbCdEf ",
            "bad_color": "#abc",
            "min": 1.5,
            "max": null,
            "text": "x",
            "periods": [
                { "starts_at": "2026-01-02T10:00", "ends_at": "2026-01-02T12:00" },
                { "starts_at": "2026-01-01T10:00", "ends_at": "2026-01-01T12:00" },
                { "starts_at": "2026-01-01T10:00", "ends_at": "2026-01-01T12:00" },
                { "starts_at": "2026-01-01T12:00", "ends_at": "2026-01-01T10:00" }
            ]
        });
        let args = Args::new(&payload).unwrap();
        let mut v = Vec::new();
        assert_eq!(
            string_set(&args, "skills", &mut v, true).unwrap(),
            vec!["Cuisine", "Accueil"]
        );
        assert_eq!(
            string_set(&args, "ids", &mut v, false).unwrap(),
            vec!["a", "A"]
        );
        assert!(string_set(&args, "missing", &mut v, false)
            .unwrap()
            .is_empty());
        assert!(string_set(&args, "text", &mut v, false).is_err());
        assert!(v.is_empty());
        string_set(&args, "long", &mut v, false).unwrap();
        assert_eq!(
            color(&args, "color", &mut v).unwrap().as_deref(),
            Some("#abcdef")
        );
        assert_eq!(color(&args, "bad_color", &mut v).unwrap(), None);
        assert_eq!(
            non_negative_integer(&args, "min", &mut v, Some(1), false).unwrap(),
            Some(1)
        );
        assert_eq!(
            non_negative_integer(&args, "max", &mut v, None, true).unwrap(),
            None
        );
        assert_eq!(
            non_negative_integer(&args, "text", &mut v, None, true)
                .unwrap_err()
                .message,
            "Invalid argument `text`: expected an integer"
        );
        let periods = availabilities(&args, "periods", &mut v).unwrap();
        assert_eq!(
            periods
                .iter()
                .map(|p| p.starts_at.as_str())
                .collect::<Vec<_>>(),
            vec!["2026-01-01 10:00:00", "2026-01-02 10:00:00"]
        );
        let messages: Vec<_> = v.iter().map(|v| v.message.as_str()).collect();
        assert_eq!(
            messages,
            vec![
                "validators.too_long",
                "validators.color_invalid",
                "validators.integer_invalid",
                "validators.availability_invalid"
            ]
        );
    }
}
