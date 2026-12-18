//! Time slots (ADM-011, ADM-017): port of `src/lib/backend/commands/time-slots.ts`. Permissions
//! use the creators of the slot's event.

use rusqlite::{params, Connection, OptionalExtension, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::events;
use crate::entities::users::CurrentUser;
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{DateTimeString, DeleteBlocker, DependentKind, Equipment, Id, Paginated};
use crate::permissions::{owner_scope, Permission};
use crate::sql::{
    all, api_datetime, count, equipment_json, exists, format_db_datetime, new_id, one,
    parse_equipment,
};
use crate::validation::{
    collect, equipment, js_trim, required_datetime, required_datetime_value, required_id,
    validate_date_range,
};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct TimeSlot {
    pub id: Id,
    pub event_id: Id,
    pub event_name: String,
    pub booth_id: Id,
    pub booth_name: String,
    /// `"<venue> - <floor> - <room> - <booth>"` (BR-050).
    pub booth_label: String,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub is_open: bool,
    pub available_equipment: Equipment,
    /// `!is_open || has an accepted scheduled activity` (TimeSlot::isClosedForPlanning).
    pub closed_for_planning: bool,
    pub scheduled_activities_count: i64,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

/// Option of the time slot select of the scheduled activity form.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct TimeSlotOption {
    pub id: Id,
    pub event_id: Id,
    pub event_name: String,
    pub booth_label: String,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub closed_for_planning: bool,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("starts_at", "ts.starts_at"),
        ("ends_at", "ts.ends_at"),
        ("event_name", "e.name COLLATE NOCASE"),
        ("booth_name", "b.name COLLATE NOCASE"),
    ],
    default: ("starts_at", "asc"),
    tie_breaker: "ts.id",
};

/// `closed_for_planning` (BR-017) is `ts.is_open = 0 OR` an accepted schedule on the slot.
const SELECT: &str = "SELECT ts.id, ts.event_id, e.name AS event_name, ts.booth_id,
        b.name AS booth_name, v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS booth_label,
        ts.starts_at, ts.ends_at, ts.is_open, ts.available_equipment,
        (ts.is_open = 0 OR EXISTS (SELECT 1 FROM scheduled_activities sa
            WHERE sa.time_slot_id = ts.id AND sa.state = 'accepted')) AS closed_for_planning,
        (SELECT COUNT(*) FROM scheduled_activities sa WHERE sa.time_slot_id = ts.id) AS scheduled_activities_count,
        ts.created_at, ts.updated_at
    FROM time_slots ts JOIN events e ON e.id = ts.event_id JOIN booths b ON b.id = ts.booth_id
         JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
         JOIN venues v ON v.id = f.venue_id";

fn to_time_slot(row: &Row) -> rusqlite::Result<TimeSlot> {
    Ok(TimeSlot {
        id: row.get("id")?,
        event_id: row.get("event_id")?,
        event_name: row.get("event_name")?,
        booth_id: row.get("booth_id")?,
        booth_name: row.get("booth_name")?,
        booth_label: row.get("booth_label")?,
        starts_at: api_datetime(row, "starts_at")?,
        ends_at: api_datetime(row, "ends_at")?,
        is_open: row.get("is_open")?,
        available_equipment: parse_equipment(&row.get::<_, String>("available_equipment")?),
        closed_for_planning: row.get("closed_for_planning")?,
        scheduled_activities_count: row.get("scheduled_activities_count")?,
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

/// `list_time_slots`: slots of the events the user created (admin: all), optionally of one
/// event/booth. Q-16/Q-18: the search covers the booth label, so "<room> <booth>" finds a slot.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    event_id: Option<String>,
    booth_id: Option<String>,
) -> AppResult<Paginated<TimeSlot>> {
    paginate(
        conn,
        &format!(
            "{SELECT}
             WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = ts.event_id AND c.user_id = ?1))
               AND (?2 IS NULL OR ts.event_id = ?2)
               AND (?3 IS NULL OR ts.booth_id = ?3)
               AND search_match(?4, e.name, v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name)"
        ),
        params![owner_scope(user), event_id, booth_id, list.search],
        list,
        to_time_slot,
    )
}

/// The slot `id`, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<TimeSlot> {
    one(
        conn,
        &format!("{SELECT} WHERE ts.id = ?1"),
        [id],
        to_time_slot,
    )
}

/// The slot, if the user has `permission` on its event (`not_found`, then `forbidden`).
pub fn find_granted(
    conn: &Connection,
    ctx: &Ctx,
    permission: Permission,
    id: &str,
) -> AppResult<TimeSlot> {
    let slot = find(conn, id)?;
    events::deny_unless(conn, ctx, permission, &slot.event_id)?;
    Ok(slot)
}

/// A validated slot, ready to be written.
pub struct TimeSlotInput {
    pub event_id: String,
    pub booth_id: String,
    pub starts_at: String,
    pub ends_at: String,
    pub is_open: bool,
    pub available_equipment: Equipment,
}

impl TimeSlotInput {
    /// `payload` of `create_time_slot` / `update_time_slot` (`exclude_id`: the updated slot). The
    /// event must exist (violation) and be editable (`forbidden`).
    pub fn from_payload(
        conn: &Connection,
        ctx: &Ctx,
        payload: &Value,
        exclude_id: Option<&str>,
    ) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let event_id = required_id(&payload, "event_id", &mut violations)?;
        let booth_id = required_id(&payload, "booth_id", &mut violations)?;
        let starts_at = required_datetime(&payload, "starts_at", &mut violations)?;
        let ends_at = required_datetime(&payload, "ends_at", &mut violations)?;
        let is_open = payload.boolean("is_open", Some(true))?;
        let available_equipment = equipment(&payload, "available_equipment", &mut violations)?;
        if !event_id.is_empty() {
            if exists(conn, "SELECT 1 FROM events WHERE id = ?1", [&event_id])? {
                events::deny_unless(conn, ctx, Permission::EventEdit, &event_id)?;
            } else {
                violations.push(Violation::new("event_id", "validators.not_found"));
            }
        }
        let input = TimeSlotInput {
            event_id,
            booth_id,
            starts_at: starts_at.unwrap_or_default(),
            ends_at: ends_at.unwrap_or_default(),
            is_open,
            available_equipment,
        };
        input.validate(conn, exclude_id, violations)?;
        Ok(input)
    }

    /// `create_time_slot_from_calendar(eventId, boothId, startsAt, endsAt)` (ADM-017 / BR-046): a
    /// selection on a booth row of the calendar, open, without equipment. The event must exist
    /// (`not_found`) and be editable (`forbidden`); then the same rules as `create_time_slot`
    /// (violations named after the payload fields `booth_id`, `starts_at`, `ends_at`).
    pub fn from_calendar(
        conn: &Connection,
        ctx: &Ctx,
        event_id: &str,
        booth_id: &str,
        starts_at: Option<&str>,
        ends_at: Option<&str>,
    ) -> AppResult<Self> {
        if !exists(conn, "SELECT 1 FROM events WHERE id = ?1", [event_id])? {
            return Err(AppError::not_found());
        }
        events::deny_unless(conn, ctx, Permission::EventEdit, event_id)?;
        let mut violations = Vec::new();
        let starts_at = required_datetime_value("starts_at", starts_at, &mut violations);
        let ends_at = required_datetime_value("ends_at", ends_at, &mut violations);
        let booth_id = js_trim(booth_id).to_string();
        if booth_id.is_empty() {
            violations.push(Violation::new("booth_id", "validators.required"));
        }
        let input = TimeSlotInput {
            event_id: event_id.to_string(),
            booth_id,
            starts_at: starts_at.unwrap_or_default(),
            ends_at: ends_at.unwrap_or_default(),
            is_open: true,
            available_equipment: Equipment::new(),
        };
        input.validate(conn, None, violations)?;
        Ok(input)
    }

    /// BR-006 (dates in order), BR-007 (inside the event), the booth exists in the venue of the
    /// event, BR-008 (no overlap on the same booth, OQ-012); fails with every violation. An empty
    /// date or id means it was already reported missing.
    fn validate(
        &self,
        conn: &Connection,
        exclude_id: Option<&str>,
        mut violations: Vec<Violation>,
    ) -> AppResult<()> {
        let starts_at = Some(self.starts_at.as_str()).filter(|s| !s.is_empty());
        let ends_at = Some(self.ends_at.as_str()).filter(|s| !s.is_empty());
        validate_date_range(starts_at, ends_at, &mut violations);
        let event: Option<(String, String, String)> = if self.event_id.is_empty() {
            None
        } else {
            conn.query_row(
                "SELECT starts_at, ends_at, venue_id FROM events WHERE id = ?1",
                [&self.event_id],
                |r| Ok((r.get(0)?, r.get(1)?, r.get(2)?)),
            )
            .optional()?
        };
        if !self.booth_id.is_empty() {
            let booth_venue: Option<String> = conn
                .query_row(
                    "SELECT f.venue_id FROM booths b JOIN rooms r ON r.id = b.room_id
                     JOIN floors f ON f.id = r.floor_id WHERE b.id = ?1",
                    [&self.booth_id],
                    |r| r.get(0),
                )
                .optional()?;
            match (booth_venue, &event) {
                (None, _) => violations.push(Violation::new("booth_id", "validators.not_found")),
                (Some(venue), Some((_, _, event_venue))) if &venue != event_venue => {
                    violations.push(Violation::new("booth_id", "validators.booth_not_in_venue"))
                }
                _ => {}
            }
        }
        if let (Some((event_start, event_end, _)), Some(s), Some(e)) = (&event, starts_at, ends_at)
        {
            // BR-007 (`TimeSlot::isEventDateValid`).
            let inside = |d: &str| d >= event_start.as_str() && d <= event_end.as_str();
            if !inside(s) || !inside(e) {
                violations.push(Violation::new(
                    "starts_at",
                    "validators.time_slot_outside_event",
                ));
            }
        }
        if let (false, false, Some(s), Some(e)) = (
            self.event_id.is_empty(),
            self.booth_id.is_empty(),
            starts_at,
            ends_at,
        ) {
            if s < e
                && exists(
                    conn,
                    "SELECT 1 FROM time_slots
                     WHERE event_id = ?1 AND booth_id = ?2 AND starts_at < ?3 AND ends_at > ?4
                       AND id <> ?5",
                    params![self.event_id, self.booth_id, e, s, exclude_id.unwrap_or("")],
                )?
            {
                violations.push(Violation::new("starts_at", "validators.time_slot_overlap"));
                violations.push(Violation::new("ends_at", ""));
            }
        }
        collect(violations)
    }
}

/// `create_time_slot`, `create_time_slot_from_calendar`.
pub fn create(conn: &Connection, ctx: &Ctx, input: TimeSlotInput) -> AppResult<TimeSlot> {
    let id = new_id();
    conn.execute(
        "INSERT INTO time_slots (id, event_id, booth_id, starts_at, ends_at, is_open,
             available_equipment, created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?8)",
        params![
            id,
            input.event_id,
            input.booth_id,
            input.starts_at,
            input.ends_at,
            input.is_open,
            equipment_json(&input.available_equipment),
            format_db_datetime(&ctx.now),
        ],
    )?;
    find(conn, &id)
}

/// `update_time_slot`.
pub fn update(
    conn: &Connection,
    ctx: &Ctx,
    slot: &TimeSlot,
    input: TimeSlotInput,
) -> AppResult<TimeSlot> {
    conn.execute(
        "UPDATE time_slots SET event_id = ?1, booth_id = ?2, starts_at = ?3, ends_at = ?4,
             is_open = ?5, available_equipment = ?6, updated_at = ?7
         WHERE id = ?8",
        params![
            input.event_id,
            input.booth_id,
            input.starts_at,
            input.ends_at,
            input.is_open,
            equipment_json(&input.available_equipment),
            format_db_datetime(&ctx.now),
            slot.id,
        ],
    )?;
    find(conn, &slot.id)
}

/// `delete_time_slot`: refused while the slot has scheduled activities (Q-23).
pub fn delete(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<()> {
    let slot = find_granted(conn, ctx, Permission::TimeSlotDelete, id)?;
    // docs/VOLUNTEERS.md C.1: volunteer shifts attached to the slot block it too.
    let shifts = count(
        conn,
        "SELECT COUNT(*) FROM volunteer_shifts WHERE time_slot_id = ?1",
        [id],
    )?;
    if slot.scheduled_activities_count > 0 || shifts > 0 {
        return Err(AppError::has_dependents(vec![
            DeleteBlocker::new(
                DependentKind::ScheduledActivity,
                slot.scheduled_activities_count,
            ),
            DeleteBlocker::new(DependentKind::VolunteerShift, shifts),
        ]));
    }
    conn.execute("DELETE FROM time_slots WHERE id = ?1", [id])?;
    Ok(())
}

/// `list_time_slot_options`: admin all; other users the slots of the events they created plus
/// the slots open to public proposals (published event allowing proposals, slot not closed for
/// planning: BR-017, OQ-010, OQ-026, PUB-007). `create_scheduled_activity` applies the same rule.
pub fn options(
    conn: &Connection,
    user: &CurrentUser,
    event_id: Option<String>,
) -> AppResult<Vec<TimeSlotOption>> {
    all(
        conn,
        "SELECT * FROM (
             SELECT ts.id, ts.event_id, e.name AS event_name,
                 v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS booth_label,
                 ts.starts_at, ts.ends_at, e.is_published, e.allow_activity_registration,
                 (ts.is_open = 0 OR EXISTS (SELECT 1 FROM scheduled_activities sa
                     WHERE sa.time_slot_id = ts.id AND sa.state = 'accepted')) AS closed_for_planning
             FROM time_slots ts JOIN events e ON e.id = ts.event_id JOIN booths b ON b.id = ts.booth_id
                  JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
                  JOIN venues v ON v.id = f.venue_id
         ) slot
         WHERE (?1 IS NULL
                OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = slot.event_id AND c.user_id = ?1)
                OR (slot.is_published = 1 AND slot.allow_activity_registration = 1 AND NOT slot.closed_for_planning))
           AND (?2 IS NULL OR slot.event_id = ?2)
         ORDER BY slot.starts_at, slot.booth_label COLLATE NOCASE, slot.id",
        params![owner_scope(user), event_id],
        |row| {
            Ok(TimeSlotOption {
                id: row.get("id")?,
                event_id: row.get("event_id")?,
                event_name: row.get("event_name")?,
                booth_label: row.get("booth_label")?,
                starts_at: api_datetime(row, "starts_at")?,
                ends_at: api_datetime(row, "ends_at")?,
                closed_for_planning: row.get("closed_for_planning")?,
            })
        },
    )
}

/// The slot is closed for planning: another schedule is already accepted on it (BR-009).
pub fn has_accepted_schedule(conn: &Connection, time_slot_id: &str) -> AppResult<bool> {
    exists(
        conn,
        "SELECT 1 FROM scheduled_activities WHERE time_slot_id = ?1 AND state = 'accepted'",
        [time_slot_id],
    )
}
