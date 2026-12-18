//! Rooms (ADM-008): port of `src/lib/backend/commands/rooms.ts`. Permissions use the creators of
//! the room's venue (BR-023); delete is admin-only. A room payload may carry its booths (nested
//! layout rules in `layout.rs`).

use rusqlite::{params, Connection, OptionalExtension};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::booths::{self, NestedBooth};
use crate::entities::layout::{self, absent, existing_id};
use crate::entities::users::CurrentUser;
use crate::entities::{floors, venues};
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{
    DeleteBlocker, DependentKind, Id, KeptLayoutItem, LayoutKind, LayoutSaveResult, Paginated, Ref,
};
use crate::permissions::{owner_scope, Permission};
use crate::sql::{all, count, new_id, one};
use crate::validation::{collect, optional_id, required_id, required_text, with_prefix};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Room {
    pub id: Id,
    pub name: String,
    pub floor_id: Id,
    pub floor_name: String,
    pub venue_id: Id,
    pub venue_name: String,
    pub booths: Vec<Ref>,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "r.name COLLATE NOCASE"),
        ("floor_name", "f.name COLLATE NOCASE"),
        ("venue_name", "v.name COLLATE NOCASE"),
    ],
    default: ("name", "asc"),
    tie_breaker: "r.id",
};

fn to_room(row: &rusqlite::Row) -> rusqlite::Result<Room> {
    Ok(Room {
        id: row.get("id")?,
        name: row.get("name")?,
        floor_id: row.get("floor_id")?,
        floor_name: row.get("floor_name")?,
        venue_id: row.get("venue_id")?,
        venue_name: row.get("venue_name")?,
        booths: Vec::new(),
    })
}

fn booths_of(conn: &Connection, room_id: &str) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT id, name FROM booths WHERE room_id = ?1 ORDER BY name COLLATE NOCASE, id",
        [room_id],
        Ref::from_row,
    )
}

/// `list_rooms`: rooms of the venues the user created (admin: all), optionally of a floor/venue.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    floor_id: Option<String>,
    venue_id: Option<String>,
) -> AppResult<Paginated<Room>> {
    let mut page = paginate(
        conn,
        "SELECT r.id, r.name, r.floor_id, f.name AS floor_name, f.venue_id, v.name AS venue_name
         FROM rooms r JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
         WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = f.venue_id AND c.user_id = ?1))
           AND (?2 IS NULL OR r.floor_id = ?2)
           AND (?3 IS NULL OR f.venue_id = ?3)
           AND search_match(?4, r.name, f.name, v.name)",
        params![owner_scope(user), floor_id, venue_id, list.search],
        list,
        to_room,
    )?;
    for room in &mut page.items {
        room.booths = booths_of(conn, &room.id)?;
    }
    Ok(page)
}

/// The room `id` with its booths, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<Room> {
    let mut room = one(
        conn,
        "SELECT r.id, r.name, r.floor_id, f.name AS floor_name, f.venue_id, v.name AS venue_name
         FROM rooms r JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
         WHERE r.id = ?1",
        [id],
        to_room,
    )?;
    room.booths = booths_of(conn, id)?;
    Ok(room)
}

/// The room, if the user has `permission` on its venue (`not_found`, then `forbidden`).
pub fn find_granted(
    conn: &Connection,
    ctx: &Ctx,
    permission: Permission,
    id: &str,
) -> AppResult<Room> {
    let room = find(conn, id)?;
    venues::deny_unless(conn, ctx, permission, &room.venue_id)?;
    Ok(room)
}

/// The venue id of a room (`None` when the room does not exist).
pub fn venue_id_of(conn: &Connection, room_id: &str) -> AppResult<Option<String>> {
    Ok(conn
        .query_row(
            "SELECT f.venue_id FROM rooms r JOIN floors f ON f.id = r.floor_id WHERE r.id = ?1",
            [room_id],
            |r| r.get(0),
        )
        .optional()?)
}

/// `payload` of `create_room` / `update_room`.
pub struct RoomInput {
    pub name: String,
    pub floor_id: String,
    /// `None` = leave the booths untouched.
    pub booths: Option<Vec<NestedBooth>>,
}

impl RoomInput {
    pub fn from_payload(payload: &Value) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let input = RoomInput {
            name: required_text(&payload, "name", &mut violations, None)?,
            floor_id: required_id(&payload, "floor_id", &mut violations)?,
            booths: booths::read_nested(&payload, "", &mut violations)?,
        };
        collect(violations)?;
        Ok(input)
    }
}

/// `create_room`: on a floor of a venue the user can edit.
pub fn create(conn: &Connection, ctx: &Ctx, input: RoomInput) -> AppResult<LayoutSaveResult<Room>> {
    let venue_id = floors::venue_id_of(conn, &input.floor_id)?;
    venues::check_editable_parent(conn, ctx, venue_id, "floor_id")?;
    let id = new_id();
    let mut kept = Vec::new();
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "INSERT INTO rooms (id, name, floor_id) VALUES (?1, ?2, ?3)",
        params![id, input.name, input.floor_id],
    )?;
    if let Some(nested) = &input.booths {
        booths::check_nested(&tx, None, nested)?;
        booths::sync(&tx, &id, nested, &mut kept)?;
    }
    tx.commit()?;
    Ok(LayoutSaveResult {
        entity: find(conn, &id)?,
        kept,
    })
}

/// `update_room`: the floor cannot change (the legacy field is disabled on edit).
pub fn update(
    conn: &Connection,
    room: &Room,
    input: RoomInput,
) -> AppResult<LayoutSaveResult<Room>> {
    if input.floor_id != room.floor_id {
        return Err(AppError::validation(vec![Violation::new(
            "floor_id",
            "validators.cannot_change",
        )]));
    }
    let mut kept = Vec::new();
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "UPDATE rooms SET name = ?1 WHERE id = ?2",
        params![input.name, room.id],
    )?;
    if let Some(nested) = &input.booths {
        booths::check_nested(&tx, Some(&room.id), nested)?;
        booths::sync(&tx, &room.id, nested, &mut kept)?;
    }
    tx.commit()?;
    Ok(LayoutSaveResult {
        entity: find(conn, &room.id)?,
        kept,
    })
}

/// `delete_room`: refused while the room has booths (OQ-016, D-3).
pub fn delete(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<()> {
    let room = find_granted(conn, ctx, Permission::VenueDelete, id)?;
    if !room.booths.is_empty() {
        return Err(AppError::has_dependents(vec![DeleteBlocker::new(
            DependentKind::Booth,
            room.booths.len() as i64,
        )]));
    }
    conn.execute("DELETE FROM rooms WHERE id = ?1", [id])?;
    Ok(())
}

/// `list_room_options`: rooms of the venues the user can edit (or of `floor_id` / `venue_id`),
/// named `"<venue> - <floor> - <room>"` (Room::__toString).
pub fn options(
    conn: &Connection,
    user: &CurrentUser,
    floor_id: Option<String>,
    venue_id: Option<String>,
) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT r.id, v.name || ' - ' || f.name || ' - ' || r.name AS name
         FROM rooms r JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
         WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = f.venue_id AND c.user_id = ?1))
           AND (?2 IS NULL OR r.floor_id = ?2)
           AND (?3 IS NULL OR f.venue_id = ?3)
         ORDER BY name COLLATE NOCASE, r.id",
        params![owner_scope(user), floor_id, venue_id],
        Ref::from_row,
    )
}

// ---------------------------------------------------------------------------------------------
// Nested rooms of a floor payload (`layout.rs`)

#[derive(Debug, Clone)]
pub struct NestedRoom {
    pub id: Option<String>,
    pub name: String,
    /// `<prefix>rooms.<index>.`, prefix of the violations.
    pub path: String,
    pub booths: Option<Vec<NestedBooth>>,
}

/// The optional `rooms` list of a floor payload (`prefix`: path of that floor).
pub fn read_nested(
    payload: &Args,
    prefix: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<Option<Vec<NestedRoom>>> {
    let Some(items) = payload.optional_object_list("rooms")? else {
        return Ok(None);
    };
    let mut rooms = Vec::new();
    for (index, item) in items.iter().enumerate() {
        let path = format!("{prefix}rooms.{index}.");
        let name = with_prefix(&path, violations, |local| {
            required_text(item, "name", local, None)
        })?;
        let booths = booths::read_nested(item, &path, violations)?;
        rooms.push(NestedRoom {
            id: optional_id(item, "id")?,
            name,
            path,
            booths,
        });
    }
    Ok(Some(rooms))
}

/// Room ids of a floor, in insertion order.
fn ids_of_floor(conn: &Connection, floor_id: Option<&str>) -> AppResult<Vec<String>> {
    all(
        conn,
        "SELECT id FROM rooms WHERE floor_id = ?1 ORDER BY rowid",
        [floor_id],
        |r| r.get(0),
    )
}

/// Pre-checks the nested ids of the rooms of a floor (`None`: a new floor).
pub fn check_nested(
    conn: &Connection,
    floor_id: Option<&str>,
    rooms: &[NestedRoom],
) -> AppResult<()> {
    let mut violations = Vec::new();
    check_nested_into(conn, floor_id, rooms, &mut violations)?;
    collect(violations)
}

/// [`check_nested`], adding the violations to those of a whole venue tree.
pub fn check_nested_into(
    conn: &Connection,
    floor_id: Option<&str>,
    rooms: &[NestedRoom],
    violations: &mut Vec<Violation>,
) -> AppResult<()> {
    let existing = ids_of_floor(conn, floor_id)?;
    layout::check_ids(
        rooms.iter().map(|r| (&r.id, r.path.as_str())),
        &existing,
        violations,
    );
    for room in rooms {
        if let Some(nested) = &room.booths {
            let room_id = existing_id(&room.id, &existing);
            booths::check_nested_into(conn, room_id.as_deref(), nested, violations)?;
        }
    }
    Ok(())
}

/// Saves the rooms of a floor as listed (inside the caller's transaction).
pub fn sync(
    conn: &Connection,
    floor_id: &str,
    rooms: &[NestedRoom],
    kept: &mut Vec<KeptLayoutItem>,
) -> AppResult<()> {
    let existing = ids_of_floor(conn, Some(floor_id))?;
    for id in absent(existing, rooms.iter().map(|r| &r.id)) {
        remove(conn, &id, kept)?;
    }
    for room in rooms {
        let id = match &room.id {
            Some(id) => {
                conn.execute(
                    "UPDATE rooms SET name = ?1 WHERE id = ?2",
                    params![room.name, id],
                )?;
                id.clone()
            }
            None => {
                let id = new_id();
                conn.execute(
                    "INSERT INTO rooms (id, name, floor_id) VALUES (?1, ?2, ?3)",
                    params![id, room.name, floor_id],
                )?;
                id
            }
        };
        if let Some(nested) = &room.booths {
            booths::sync(conn, &id, nested, kept)?;
        }
    }
    Ok(())
}

/// Deletes a room left out of the payload with its booths, or keeps it whole when time slots use
/// one of its booths (Q-13).
fn remove(conn: &Connection, id: &str, kept: &mut Vec<KeptLayoutItem>) -> AppResult<()> {
    let used = count(
        conn,
        "SELECT COUNT(*) FROM time_slots WHERE booth_id IN (SELECT id FROM booths WHERE room_id = ?1)",
        [id],
    )?;
    if used > 0 {
        kept.push(layout::kept_item(
            conn,
            LayoutKind::Room,
            id,
            used,
            "SELECT r.name, v.name || ' - ' || f.name || ' - ' || r.name
             FROM rooms r JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
             WHERE r.id = ?1",
        )?);
        return Ok(());
    }
    conn.execute("DELETE FROM booths WHERE room_id = ?1", [id])?;
    conn.execute("DELETE FROM rooms WHERE id = ?1", [id])?;
    Ok(())
}
