//! Attendees of a scheduled activity: the back-office list (OQ-009, D-3: read-only, admins and
//! event owners) and the public registration (PUB-006), port of
//! `src/lib/backend/commands/attendees.ts` and of `register_attendee` in
//! `src/lib/backend/commands/public.ts`.

use rusqlite::{params, Connection, Row};
use serde::{Deserialize, Serialize};

use crate::entities::users::CurrentUser;
use crate::error::AppResult;
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{Id, Paginated};
use crate::permissions::owner_scope;
use crate::sql::{new_id, one};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Attendee {
    pub id: Id,
    pub name: String,
    pub number_of_attendees: i64,
    pub scheduled_activity_id: Id,
    pub registered_by_id: Id,
    pub registered_by_username: String,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "at.name COLLATE NOCASE"),
        ("number_of_attendees", "at.number_of_attendees"),
    ],
    default: ("name", "asc"),
    tie_breaker: "at.id",
};

fn to_attendee(row: &Row) -> rusqlite::Result<Attendee> {
    Ok(Attendee {
        id: row.get("id")?,
        name: row.get("name")?,
        number_of_attendees: row.get("number_of_attendees")?,
        scheduled_activity_id: row.get("scheduled_activity_id")?,
        registered_by_id: row.get("registered_by_id")?,
        registered_by_username: row.get("registered_by_username")?,
    })
}

/// `list_attendees`: attendees of the events the user created (admin: all), optionally of one
/// scheduled activity.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    scheduled_activity_id: Option<String>,
) -> AppResult<Paginated<Attendee>> {
    paginate(
        conn,
        "SELECT at.id, at.name, at.number_of_attendees, at.scheduled_activity_id,
                at.registered_by_id, u.username AS registered_by_username
         FROM attendees at JOIN users u ON u.id = at.registered_by_id
              JOIN scheduled_activities sa ON sa.id = at.scheduled_activity_id
              JOIN time_slots ts ON ts.id = sa.time_slot_id
         WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = ts.event_id AND c.user_id = ?1))
           AND (?2 IS NULL OR at.scheduled_activity_id = ?2)
           AND search_match(?3, at.name, u.username)",
        params![owner_scope(user), scheduled_activity_id, list.search],
        list,
        to_attendee,
    )
}

/// Registers `number_of_attendees` people named `name` to a schedule, for the user `user_id`.
pub fn insert(
    conn: &Connection,
    scheduled_activity_id: &str,
    user_id: &str,
    name: &str,
    number_of_attendees: i64,
) -> AppResult<Attendee> {
    let id = new_id();
    conn.execute(
        "INSERT INTO attendees (id, name, number_of_attendees, scheduled_activity_id, registered_by_id)
         VALUES (?1, ?2, ?3, ?4, ?5)",
        params![id, name, number_of_attendees, scheduled_activity_id, user_id],
    )?;
    one(
        conn,
        "SELECT at.id, at.name, at.number_of_attendees, at.scheduled_activity_id,
                at.registered_by_id, u.username AS registered_by_username
         FROM attendees at JOIN users u ON u.id = at.registered_by_id
         WHERE at.id = ?1",
        [&id],
        to_attendee,
    )
}
