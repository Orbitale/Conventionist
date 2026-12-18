//! Booths (ADM-009): port of `src/lib/backend/commands/booths.ts`. Permissions use the creators
//! of the booth's venue (BR-023); delete is admin-only.

use rusqlite::{params, Connection, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::layout::{self, absent};
use crate::entities::users::CurrentUser;
use crate::entities::{rooms, venues};
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{
    DeleteBlocker, DependentKind, Equipment, Id, KeptLayoutItem, LayoutKind, Paginated,
};
use crate::permissions::{owner_scope, Permission};
use crate::sql::{all, count, equipment_json, new_id, one, parse_equipment};
use crate::validation::{
    collect, equipment, optional_id, optional_positive_integer, required_id, required_text,
    with_prefix,
};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Booth {
    pub id: Id,
    pub name: String,
    pub max_number_of_participants: Option<i64>,
    pub available_equipment: Equipment,
    pub allow_attendee_registration: bool,
    pub room_id: Id,
    pub room_name: String,
    pub floor_id: Id,
    pub floor_name: String,
    pub venue_id: Id,
    pub venue_name: String,
    /// `"<venue> - <floor> - <room> - <booth>"` (Booth::__toString, BR-050).
    pub label: String,
}

/// Option of the booth select of the time slot form.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct BoothOption {
    pub id: Id,
    pub name: String,
    /// `"<venue> - <floor> - <room> - <booth>"` (BR-050).
    pub label: String,
    pub venue_id: Id,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "b.name COLLATE NOCASE"),
        ("room_name", "r.name COLLATE NOCASE"),
        ("max_number_of_participants", "b.max_number_of_participants"),
    ],
    default: ("name", "asc"),
    tie_breaker: "b.id",
};

fn to_booth(row: &Row) -> rusqlite::Result<Booth> {
    Ok(Booth {
        id: row.get("id")?,
        name: row.get("name")?,
        max_number_of_participants: row.get("max_number_of_participants")?,
        available_equipment: parse_equipment(&row.get::<_, String>("available_equipment")?),
        allow_attendee_registration: row.get("allow_attendee_registration")?,
        room_id: row.get("room_id")?,
        room_name: row.get("room_name")?,
        floor_id: row.get("floor_id")?,
        floor_name: row.get("floor_name")?,
        venue_id: row.get("venue_id")?,
        venue_name: row.get("venue_name")?,
        label: row.get("label")?,
    })
}

fn to_option(row: &Row) -> rusqlite::Result<BoothOption> {
    Ok(BoothOption {
        id: row.get("id")?,
        name: row.get("name")?,
        label: row.get("label")?,
        venue_id: row.get("venue_id")?,
    })
}

/// `list_booths`: booths of the venues the user created (admin: all), optionally of a
/// room/floor/venue.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    room_id: Option<String>,
    floor_id: Option<String>,
    venue_id: Option<String>,
) -> AppResult<Paginated<Booth>> {
    paginate(
        conn,
        "SELECT b.id, b.name, b.max_number_of_participants, b.available_equipment,
                b.allow_attendee_registration, b.room_id, r.name AS room_name, r.floor_id,
                f.name AS floor_name, f.venue_id, v.name AS venue_name,
                v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS label
         FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
              JOIN venues v ON v.id = f.venue_id
         WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = f.venue_id AND c.user_id = ?1))
           AND (?2 IS NULL OR b.room_id = ?2)
           AND (?3 IS NULL OR r.floor_id = ?3)
           AND (?4 IS NULL OR f.venue_id = ?4)
           AND search_match(?5, b.name, r.name, f.name, v.name)",
        params![owner_scope(user), room_id, floor_id, venue_id, list.search],
        list,
        to_booth,
    )
}

/// The booth `id`, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<Booth> {
    one(
        conn,
        "SELECT b.id, b.name, b.max_number_of_participants, b.available_equipment,
                b.allow_attendee_registration, b.room_id, r.name AS room_name, r.floor_id,
                f.name AS floor_name, f.venue_id, v.name AS venue_name,
                v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS label
         FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
              JOIN venues v ON v.id = f.venue_id
         WHERE b.id = ?1",
        [id],
        to_booth,
    )
}

/// The booth, if the user has `permission` on its venue (`not_found`, then `forbidden`).
pub fn find_granted(
    conn: &Connection,
    ctx: &Ctx,
    permission: Permission,
    id: &str,
) -> AppResult<Booth> {
    let booth = find(conn, id)?;
    venues::deny_unless(conn, ctx, permission, &booth.venue_id)?;
    Ok(booth)
}

/// The fields of a booth payload, also those of the nested booths of a room payload.
#[derive(Debug, Clone)]
pub struct BoothFields {
    pub name: String,
    pub max_number_of_participants: Option<i64>,
    pub available_equipment: Equipment,
    pub allow_attendee_registration: bool,
}

impl BoothFields {
    /// Name required, BR-037 equipment, BR-051 default (`allow_attendee_registration: true`).
    fn read(payload: &Args, violations: &mut Vec<Violation>) -> AppResult<Self> {
        Ok(BoothFields {
            name: required_text(payload, "name", violations, None)?,
            max_number_of_participants: optional_positive_integer(
                payload,
                "max_number_of_participants",
                violations,
            )?,
            available_equipment: equipment(payload, "available_equipment", violations)?,
            allow_attendee_registration: payload
                .boolean("allow_attendee_registration", Some(true))?,
        })
    }
}

/// `payload` of `create_booth` / `update_booth`.
pub struct BoothInput {
    pub fields: BoothFields,
    pub room_id: String,
}

impl BoothInput {
    pub fn from_payload(payload: &Value) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let input = BoothInput {
            fields: BoothFields::read(&payload, &mut violations)?,
            room_id: required_id(&payload, "room_id", &mut violations)?,
        };
        collect(violations)?;
        Ok(input)
    }
}

/// `create_booth`: in a room of a venue the user can edit.
pub fn create(conn: &Connection, ctx: &Ctx, input: BoothInput) -> AppResult<Booth> {
    let venue_id = rooms::venue_id_of(conn, &input.room_id)?;
    venues::check_editable_parent(conn, ctx, venue_id, "room_id")?;
    let id = new_id();
    let f = &input.fields;
    conn.execute(
        "INSERT INTO booths (id, name, max_number_of_participants, available_equipment,
             allow_attendee_registration, room_id)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
        params![
            id,
            f.name,
            f.max_number_of_participants,
            equipment_json(&f.available_equipment),
            f.allow_attendee_registration,
            input.room_id
        ],
    )?;
    find(conn, &id)
}

/// `update_booth`: the booth may move to a room of a venue the user can edit.
pub fn update(conn: &Connection, ctx: &Ctx, booth: &Booth, input: BoothInput) -> AppResult<Booth> {
    if input.room_id != booth.room_id {
        let venue_id = rooms::venue_id_of(conn, &input.room_id)?;
        venues::check_editable_parent(conn, ctx, venue_id, "room_id")?;
    }
    let f = &input.fields;
    conn.execute(
        "UPDATE booths SET name = ?1, max_number_of_participants = ?2, available_equipment = ?3,
             allow_attendee_registration = ?4, room_id = ?5
         WHERE id = ?6",
        params![
            f.name,
            f.max_number_of_participants,
            equipment_json(&f.available_equipment),
            f.allow_attendee_registration,
            input.room_id,
            booth.id
        ],
    )?;
    find(conn, &booth.id)
}

/// `delete_booth`: refused while time slots or volunteer posts use the booth (OQ-016, D-3,
/// docs/VOLUNTEERS.md C.1).
pub fn delete(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<()> {
    find_granted(conn, ctx, Permission::VenueDelete, id)?;
    let slots = count(
        conn,
        "SELECT COUNT(*) FROM time_slots WHERE booth_id = ?1",
        [id],
    )?;
    let posts = count(
        conn,
        "SELECT COUNT(*) FROM volunteer_posts WHERE booth_id = ?1",
        [id],
    )?;
    if slots > 0 || posts > 0 {
        return Err(AppError::has_dependents(vec![
            DeleteBlocker::new(DependentKind::TimeSlot, slots),
            DeleteBlocker::new(DependentKind::VolunteerPost, posts),
        ]));
    }
    conn.execute("DELETE FROM booths WHERE id = ?1", [id])?;
    Ok(())
}

/// `list_booth_options`: booths of the venues the user can edit (or of `venue_id`), by label.
pub fn options(
    conn: &Connection,
    user: &CurrentUser,
    venue_id: Option<String>,
) -> AppResult<Vec<BoothOption>> {
    all(
        conn,
        "SELECT b.id, b.name, v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS label,
                f.venue_id
         FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
              JOIN venues v ON v.id = f.venue_id
         WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = f.venue_id AND c.user_id = ?1))
           AND (?2 IS NULL OR f.venue_id = ?2)
         ORDER BY label COLLATE NOCASE, b.id",
        params![owner_scope(user), venue_id],
        to_option,
    )
}

/// `list_event_booth_options`: booths of the venue of an event the user created (admin: any).
pub fn options_of_event(
    conn: &Connection,
    user: &CurrentUser,
    event_id: &str,
) -> AppResult<Vec<BoothOption>> {
    all(
        conn,
        "SELECT b.id, b.name, v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS label,
                f.venue_id
         FROM events e JOIN floors f ON f.venue_id = e.venue_id JOIN rooms r ON r.floor_id = f.id
              JOIN booths b ON b.room_id = r.id JOIN venues v ON v.id = f.venue_id
         WHERE e.id = ?1
           AND (?2 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = e.id AND c.user_id = ?2))
         ORDER BY label COLLATE NOCASE, b.id",
        params![event_id, owner_scope(user)],
        to_option,
    )
}

// ---------------------------------------------------------------------------------------------
// Nested booths of a room payload (`layout.rs`)

#[derive(Debug, Clone)]
pub struct NestedBooth {
    pub id: Option<String>,
    /// `<prefix>booths.<index>.`, prefix of the violations.
    pub path: String,
    pub fields: BoothFields,
}

/// The optional `booths` list of a room payload (`prefix`: path of that room).
pub fn read_nested(
    payload: &Args,
    prefix: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<Option<Vec<NestedBooth>>> {
    let Some(items) = payload.optional_object_list("booths")? else {
        return Ok(None);
    };
    let mut booths = Vec::new();
    for (index, item) in items.iter().enumerate() {
        let path = format!("{prefix}booths.{index}.");
        let fields = with_prefix(&path, violations, |local| BoothFields::read(item, local))?;
        booths.push(NestedBooth {
            id: optional_id(item, "id")?,
            path,
            fields,
        });
    }
    Ok(Some(booths))
}

/// Booth ids of a room, in insertion order.
fn ids_of_room(conn: &Connection, room_id: Option<&str>) -> AppResult<Vec<String>> {
    all(
        conn,
        "SELECT id FROM booths WHERE room_id = ?1 ORDER BY rowid",
        [room_id],
        |r| r.get(0),
    )
}

/// Pre-checks the nested ids of the booths of a room (`None`: a new room).
pub fn check_nested(
    conn: &Connection,
    room_id: Option<&str>,
    booths: &[NestedBooth],
) -> AppResult<()> {
    let mut violations = Vec::new();
    check_nested_into(conn, room_id, booths, &mut violations)?;
    collect(violations)
}

/// [`check_nested`], adding the violations to those of a whole tree.
pub fn check_nested_into(
    conn: &Connection,
    room_id: Option<&str>,
    booths: &[NestedBooth],
    violations: &mut Vec<Violation>,
) -> AppResult<()> {
    let existing = ids_of_room(conn, room_id)?;
    layout::check_ids(
        booths.iter().map(|b| (&b.id, b.path.as_str())),
        &existing,
        violations,
    );
    Ok(())
}

/// Saves the booths of a room as listed (inside the caller's transaction).
pub fn sync(
    conn: &Connection,
    room_id: &str,
    booths: &[NestedBooth],
    kept: &mut Vec<KeptLayoutItem>,
) -> AppResult<()> {
    let existing = ids_of_room(conn, Some(room_id))?;
    for id in absent(existing, booths.iter().map(|b| &b.id)) {
        remove(conn, &id, kept)?;
    }
    for booth in booths {
        let f = &booth.fields;
        let equipment = equipment_json(&f.available_equipment);
        match &booth.id {
            Some(id) => conn.execute(
                "UPDATE booths SET name = ?1, max_number_of_participants = ?2,
                     available_equipment = ?3, allow_attendee_registration = ?4
                 WHERE id = ?5",
                params![
                    f.name,
                    f.max_number_of_participants,
                    equipment,
                    f.allow_attendee_registration,
                    id
                ],
            )?,
            None => conn.execute(
                "INSERT INTO booths (id, name, max_number_of_participants, available_equipment,
                     allow_attendee_registration, room_id)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
                params![
                    new_id(),
                    f.name,
                    f.max_number_of_participants,
                    equipment,
                    f.allow_attendee_registration,
                    room_id
                ],
            )?,
        };
    }
    Ok(())
}

/// Deletes a booth left out of the payload, or keeps it when time slots use it (Q-13).
fn remove(conn: &Connection, id: &str, kept: &mut Vec<KeptLayoutItem>) -> AppResult<()> {
    let used = count(
        conn,
        "SELECT COUNT(*) FROM time_slots WHERE booth_id = ?1",
        [id],
    )?;
    if used > 0 {
        kept.push(layout::kept_item(
            conn,
            LayoutKind::Booth,
            id,
            used,
            "SELECT b.name, v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name
             FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
                  JOIN venues v ON v.id = f.venue_id
             WHERE b.id = ?1",
        )?);
        return Ok(());
    }
    conn.execute("DELETE FROM booths WHERE id = ?1", [id])?;
    Ok(())
}
