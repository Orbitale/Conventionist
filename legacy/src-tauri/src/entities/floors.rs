//! Floors (ADM-007): port of `src/lib/backend/commands/floors.ts`. Permissions use the creators
//! of the floor's venue (BR-023); delete is admin-only. A floor payload may carry its rooms (and
//! their booths): nested layout rules in `layout.rs`.

use rusqlite::{params, Connection, OptionalExtension};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::layout::{self, absent, existing_id};
use crate::entities::rooms::{self, NestedRoom};
use crate::entities::users::CurrentUser;
use crate::entities::venues;
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{
    DeleteBlocker, DependentKind, Id, KeptLayoutItem, LayoutKind, LayoutSaveResult, Paginated, Ref,
};
use crate::permissions::{owner_scope, Permission};
use crate::sql::{all, count, new_id, one};
use crate::validation::{collect, optional_id, required_id, required_text, with_prefix};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Floor {
    pub id: Id,
    pub name: String,
    pub venue_id: Id,
    pub venue_name: String,
    pub rooms: Vec<Ref>,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "f.name COLLATE NOCASE"),
        ("venue_name", "v.name COLLATE NOCASE"),
    ],
    default: ("name", "asc"),
    tie_breaker: "f.id",
};

fn rooms_of(conn: &Connection, floor_id: &str) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT id, name FROM rooms WHERE floor_id = ?1 ORDER BY name COLLATE NOCASE, id",
        [floor_id],
        Ref::from_row,
    )
}

/// `list_floors`: floors of the venues the user created (admin: all), optionally of one venue.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    venue_id: Option<String>,
) -> AppResult<Paginated<Floor>> {
    let mut page = paginate(
        conn,
        "SELECT f.id, f.name, f.venue_id, v.name AS venue_name
         FROM floors f JOIN venues v ON v.id = f.venue_id
         WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = f.venue_id AND c.user_id = ?1))
           AND (?2 IS NULL OR f.venue_id = ?2)
           AND search_match(?3, f.name, v.name)",
        params![owner_scope(user), venue_id, list.search],
        list,
        |row| {
            Ok(Floor {
                id: row.get("id")?,
                name: row.get("name")?,
                venue_id: row.get("venue_id")?,
                venue_name: row.get("venue_name")?,
                rooms: Vec::new(),
            })
        },
    )?;
    for floor in &mut page.items {
        floor.rooms = rooms_of(conn, &floor.id)?;
    }
    Ok(page)
}

/// The floor `id` with its rooms, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<Floor> {
    let mut floor = one(
        conn,
        "SELECT f.id, f.name, f.venue_id, v.name AS venue_name
         FROM floors f JOIN venues v ON v.id = f.venue_id WHERE f.id = ?1",
        [id],
        |row| {
            Ok(Floor {
                id: row.get("id")?,
                name: row.get("name")?,
                venue_id: row.get("venue_id")?,
                venue_name: row.get("venue_name")?,
                rooms: Vec::new(),
            })
        },
    )?;
    floor.rooms = rooms_of(conn, id)?;
    Ok(floor)
}

/// The floor, if the user has `permission` on its venue (`not_found`, then `forbidden`).
pub fn find_granted(
    conn: &Connection,
    ctx: &Ctx,
    permission: Permission,
    id: &str,
) -> AppResult<Floor> {
    let floor = find(conn, id)?;
    venues::deny_unless(conn, ctx, permission, &floor.venue_id)?;
    Ok(floor)
}

/// The venue id of a floor (`None` when the floor does not exist).
pub fn venue_id_of(conn: &Connection, floor_id: &str) -> AppResult<Option<String>> {
    Ok(conn
        .query_row(
            "SELECT venue_id FROM floors WHERE id = ?1",
            [floor_id],
            |r| r.get(0),
        )
        .optional()?)
}

/// `payload` of `create_floor` / `update_floor`.
pub struct FloorInput {
    pub name: String,
    pub venue_id: String,
    /// `None` = leave the rooms untouched.
    pub rooms: Option<Vec<NestedRoom>>,
}

impl FloorInput {
    pub fn from_payload(payload: &Value) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let input = FloorInput {
            name: required_text(&payload, "name", &mut violations, None)?,
            venue_id: required_id(&payload, "venue_id", &mut violations)?,
            rooms: rooms::read_nested(&payload, "", &mut violations)?,
        };
        collect(violations)?;
        Ok(input)
    }
}

/// `create_floor`: in a venue the user can edit.
pub fn create(
    conn: &Connection,
    ctx: &Ctx,
    input: FloorInput,
) -> AppResult<LayoutSaveResult<Floor>> {
    let venue_exists = conn
        .query_row(
            "SELECT id FROM venues WHERE id = ?1",
            [&input.venue_id],
            |r| r.get::<_, String>(0),
        )
        .optional()?;
    venues::check_editable_parent(conn, ctx, venue_exists, "venue_id")?;
    let id = new_id();
    let mut kept = Vec::new();
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "INSERT INTO floors (id, name, venue_id) VALUES (?1, ?2, ?3)",
        params![id, input.name, input.venue_id],
    )?;
    if let Some(nested) = &input.rooms {
        rooms::check_nested(&tx, None, nested)?;
        rooms::sync(&tx, &id, nested, &mut kept)?;
    }
    tx.commit()?;
    Ok(LayoutSaveResult {
        entity: find(conn, &id)?,
        kept,
    })
}

/// `update_floor`: the venue cannot change (the legacy field is disabled on edit).
pub fn update(
    conn: &Connection,
    floor: &Floor,
    input: FloorInput,
) -> AppResult<LayoutSaveResult<Floor>> {
    if input.venue_id != floor.venue_id {
        return Err(AppError::validation(vec![Violation::new(
            "venue_id",
            "validators.cannot_change",
        )]));
    }
    let mut kept = Vec::new();
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "UPDATE floors SET name = ?1 WHERE id = ?2",
        params![input.name, floor.id],
    )?;
    if let Some(nested) = &input.rooms {
        rooms::check_nested(&tx, Some(&floor.id), nested)?;
        rooms::sync(&tx, &floor.id, nested, &mut kept)?;
    }
    tx.commit()?;
    Ok(LayoutSaveResult {
        entity: find(conn, &floor.id)?,
        kept,
    })
}

/// `delete_floor`: refused while the floor has rooms (OQ-016, D-3).
pub fn delete(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<()> {
    let floor = find_granted(conn, ctx, Permission::VenueDelete, id)?;
    if !floor.rooms.is_empty() {
        return Err(AppError::has_dependents(vec![DeleteBlocker::new(
            DependentKind::Room,
            floor.rooms.len() as i64,
        )]));
    }
    conn.execute("DELETE FROM floors WHERE id = ?1", [id])?;
    Ok(())
}

/// `list_floor_options`: floors of the venues the user can edit (or of `venue_id`), named
/// `"<venue> - <floor>"` (Floor::__toString).
pub fn options(
    conn: &Connection,
    user: &CurrentUser,
    venue_id: Option<String>,
) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT f.id, v.name || ' - ' || f.name AS name
         FROM floors f JOIN venues v ON v.id = f.venue_id
         WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = f.venue_id AND c.user_id = ?1))
           AND (?2 IS NULL OR f.venue_id = ?2)
         ORDER BY v.name COLLATE NOCASE, f.name COLLATE NOCASE, f.id",
        params![owner_scope(user), venue_id],
        Ref::from_row,
    )
}

// ---------------------------------------------------------------------------------------------
// Nested floors of a venue payload (`layout.rs`)

#[derive(Debug, Clone)]
pub struct NestedFloor {
    pub id: Option<String>,
    pub name: String,
    /// `floors.<index>.`, prefix of the violations.
    pub path: String,
    pub rooms: Option<Vec<NestedRoom>>,
}

/// The optional `floors` list of a venue payload.
pub fn read_nested(
    payload: &Args,
    violations: &mut Vec<Violation>,
) -> AppResult<Option<Vec<NestedFloor>>> {
    let Some(items) = payload.optional_object_list("floors")? else {
        return Ok(None);
    };
    let mut floors = Vec::new();
    for (index, item) in items.iter().enumerate() {
        let path = format!("floors.{index}.");
        let name = with_prefix(&path, violations, |local| {
            required_text(item, "name", local, None)
        })?;
        let rooms = rooms::read_nested(item, &path, violations)?;
        floors.push(NestedFloor {
            id: optional_id(item, "id")?,
            name,
            path,
            rooms,
        });
    }
    Ok(Some(floors))
}

/// Floor ids of a venue, in insertion order (deterministic `kept` order, like the TS).
fn ids_of_venue(conn: &Connection, venue_id: Option<&str>) -> AppResult<Vec<String>> {
    all(
        conn,
        "SELECT id FROM floors WHERE venue_id = ?1 ORDER BY rowid",
        [venue_id],
        |r| r.get(0),
    )
}

/// Pre-checks every nested id of the tree, before writing anything (`venue_id`: `None` on create).
pub fn check_nested(
    conn: &Connection,
    venue_id: Option<&str>,
    floors: &[NestedFloor],
) -> AppResult<()> {
    let mut violations = Vec::new();
    let existing = ids_of_venue(conn, venue_id)?;
    layout::check_ids(
        floors.iter().map(|f| (&f.id, f.path.as_str())),
        &existing,
        &mut violations,
    );
    for floor in floors {
        if let Some(nested) = &floor.rooms {
            let floor_id = existing_id(&floor.id, &existing);
            rooms::check_nested_into(conn, floor_id.as_deref(), nested, &mut violations)?;
        }
    }
    collect(violations)
}

/// Saves the floors of a venue as listed (inside the caller's transaction).
pub fn sync(
    conn: &Connection,
    venue_id: &str,
    floors: &[NestedFloor],
    kept: &mut Vec<KeptLayoutItem>,
) -> AppResult<()> {
    let existing = ids_of_venue(conn, Some(venue_id))?;
    for id in absent(existing, floors.iter().map(|f| &f.id)) {
        remove(conn, &id, kept)?;
    }
    for floor in floors {
        let id = match &floor.id {
            Some(id) => {
                conn.execute(
                    "UPDATE floors SET name = ?1 WHERE id = ?2",
                    params![floor.name, id],
                )?;
                id.clone()
            }
            None => {
                let id = new_id();
                conn.execute(
                    "INSERT INTO floors (id, name, venue_id) VALUES (?1, ?2, ?3)",
                    params![id, floor.name, venue_id],
                )?;
                id
            }
        };
        if let Some(nested) = &floor.rooms {
            rooms::sync(conn, &id, nested, kept)?;
        }
    }
    Ok(())
}

/// Deletes a floor left out of the payload with its rooms and booths, or keeps it whole when time
/// slots use one of its booths (Q-13).
fn remove(conn: &Connection, id: &str, kept: &mut Vec<KeptLayoutItem>) -> AppResult<()> {
    let used = count(
        conn,
        "SELECT COUNT(*) FROM time_slots WHERE booth_id IN
             (SELECT b.id FROM booths b JOIN rooms r ON r.id = b.room_id WHERE r.floor_id = ?1)",
        [id],
    )?;
    if used > 0 {
        kept.push(layout::kept_item(
            conn,
            LayoutKind::Floor,
            id,
            used,
            "SELECT f.name, v.name || ' - ' || f.name
             FROM floors f JOIN venues v ON v.id = f.venue_id WHERE f.id = ?1",
        )?);
        return Ok(());
    }
    conn.execute(
        "DELETE FROM booths WHERE room_id IN (SELECT id FROM rooms WHERE floor_id = ?1)",
        [id],
    )?;
    conn.execute("DELETE FROM rooms WHERE floor_id = ?1", [id])?;
    conn.execute("DELETE FROM floors WHERE id = ?1", [id])?;
    Ok(())
}
