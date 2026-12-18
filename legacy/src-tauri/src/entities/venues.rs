//! Venues: port of `src/lib/backend/commands/venues.ts` (legacy `src/Entity/Venue.php`,
//! `VenueCrudController.php`, `VenueVoter.php`). Floors, rooms and booths use the creators of
//! their venue for their permissions (BR-023).

use rusqlite::{params, Connection};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::floors::{self, NestedFloor};
use crate::entities::users::{self, CurrentUser};
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{
    DateTimeString, DeleteBlocker, DependentKind, Id, LayoutSaveResult, Paginated, Ref,
};
use crate::permissions::{deny_unless_granted, is_admin, owner_scope, Permission, Subject};
use crate::sql::{all, api_datetime, count, format_db_datetime, new_id, one, split_ids};
use crate::validation::{
    collect, nullable_text, required_text, required_text_value, validate_email, validate_map_image,
    MapImage,
};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VenueListItem {
    pub id: Id,
    pub name: String,
    pub address1: Option<String>,
    pub address2: Option<String>,
    pub state: Option<String>,
    pub zip_code: Option<String>,
    pub city: Option<String>,
    pub country: Option<String>,
    pub latitude: Option<String>,
    pub longitude: Option<String>,
    pub contact_name: Option<String>,
    pub contact_email: Option<String>,
    pub contact_phone: Option<String>,
    pub has_map: bool,
    pub floors_count: i64,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Venue {
    pub id: Id,
    pub name: String,
    pub address1: Option<String>,
    pub address2: Option<String>,
    pub state: Option<String>,
    pub zip_code: Option<String>,
    pub city: Option<String>,
    pub country: Option<String>,
    pub latitude: Option<String>,
    pub longitude: Option<String>,
    pub contact_name: Option<String>,
    pub contact_email: Option<String>,
    pub contact_phone: Option<String>,
    pub map_image: Option<String>,
    pub map_width: Option<i64>,
    pub map_height: Option<i64>,
    pub map_mime_type: Option<String>,
    pub creator_ids: Vec<Id>,
    /// Creators with `name = "username (email)"` (BR-050), sorted by username.
    pub creators: Vec<Ref>,
    pub floors: Vec<Ref>,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "v.name COLLATE NOCASE"),
        ("city", "v.city COLLATE NOCASE"),
        ("created_at", "v.created_at"),
        ("updated_at", "v.updated_at"),
    ],
    default: ("created_at", "desc"),
    tie_breaker: "v.id",
};

/// `list_venues`: the venues the user created (admin: all).
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
) -> AppResult<Paginated<VenueListItem>> {
    paginate(
        conn,
        "SELECT v.id, v.name, v.address1, v.address2, v.state, v.zip_code, v.city, v.country,
                v.latitude, v.longitude, v.contact_name, v.contact_email, v.contact_phone,
                v.map_image IS NOT NULL AS has_map, v.created_at, v.updated_at,
                (SELECT COUNT(*) FROM floors f WHERE f.venue_id = v.id) AS floors_count
         FROM venues v
         WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = v.id AND c.user_id = ?1))
           AND search_match(?2, v.name, v.city, v.address1, v.zip_code, v.country)",
        params![owner_scope(user), list.search],
        list,
        |row| {
            Ok(VenueListItem {
                id: row.get("id")?,
                name: row.get("name")?,
                address1: row.get("address1")?,
                address2: row.get("address2")?,
                state: row.get("state")?,
                zip_code: row.get("zip_code")?,
                city: row.get("city")?,
                country: row.get("country")?,
                latitude: row.get("latitude")?,
                longitude: row.get("longitude")?,
                contact_name: row.get("contact_name")?,
                contact_email: row.get("contact_email")?,
                contact_phone: row.get("contact_phone")?,
                has_map: row.get("has_map")?,
                floors_count: row.get("floors_count")?,
                created_at: api_datetime(row, "created_at")?,
                updated_at: api_datetime(row, "updated_at")?,
            })
        },
    )
}

/// The venue `id` with its floors and creators, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<Venue> {
    let mut venue = one(
        conn,
        "SELECT v.id, v.name, v.address1, v.address2, v.state, v.zip_code, v.city, v.country,
                v.latitude, v.longitude, v.contact_name, v.contact_email, v.contact_phone,
                v.map_image, v.map_width, v.map_height, v.map_mime_type, v.created_at, v.updated_at
         FROM venues v WHERE v.id = ?1",
        [id],
        |row| {
            Ok(Venue {
                id: row.get("id")?,
                name: row.get("name")?,
                address1: row.get("address1")?,
                address2: row.get("address2")?,
                state: row.get("state")?,
                zip_code: row.get("zip_code")?,
                city: row.get("city")?,
                country: row.get("country")?,
                latitude: row.get("latitude")?,
                longitude: row.get("longitude")?,
                contact_name: row.get("contact_name")?,
                contact_email: row.get("contact_email")?,
                contact_phone: row.get("contact_phone")?,
                map_image: row.get("map_image")?,
                map_width: row.get("map_width")?,
                map_height: row.get("map_height")?,
                map_mime_type: row.get("map_mime_type")?,
                creator_ids: Vec::new(),
                creators: Vec::new(),
                floors: Vec::new(),
                created_at: api_datetime(row, "created_at")?,
                updated_at: api_datetime(row, "updated_at")?,
            })
        },
    )?;
    venue.creator_ids = creator_ids(conn, id)?;
    venue.creators = all(
        conn,
        "SELECT u.id, u.username, u.email FROM venue_creators c JOIN users u ON u.id = c.user_id
         WHERE c.venue_id = ?1 ORDER BY u.username COLLATE NOCASE, u.id",
        [id],
        users::label_ref,
    )?;
    venue.floors = all(
        conn,
        "SELECT id, name FROM floors WHERE venue_id = ?1 ORDER BY name COLLATE NOCASE, id",
        [id],
        Ref::from_row,
    )?;
    Ok(venue)
}

/// Ids of the creators of a venue (the permission subject of the venue and of its layout).
pub fn creator_ids(conn: &Connection, venue_id: &str) -> AppResult<Vec<String>> {
    let ids: Option<String> = conn.query_row(
        "SELECT GROUP_CONCAT(user_id) FROM venue_creators WHERE venue_id = ?1",
        [venue_id],
        |r| r.get(0),
    )?;
    Ok(split_ids(ids))
}

/// `forbidden` unless the user has `permission` on the venue `venue_id` (or a part of its layout).
pub fn deny_unless(
    conn: &Connection,
    ctx: &Ctx,
    permission: Permission,
    venue_id: &str,
) -> AppResult<()> {
    let subject = Subject::creators(&creator_ids(conn, venue_id)?);
    deny_unless_granted(ctx, permission, Some(&subject))?;
    Ok(())
}

/// The venue, if the user may see it (`not_found`, then `forbidden`).
pub fn find_visible(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<Venue> {
    let venue = find(conn, id)?;
    deny_unless_granted(
        ctx,
        Permission::VenueView,
        Some(&Subject::creators(&venue.creator_ids)),
    )?;
    Ok(venue)
}

/// The venue, if the user may edit it (`not_found`, then `forbidden`).
pub fn find_editable(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<Venue> {
    let venue = find(conn, id)?;
    deny_unless_granted(
        ctx,
        Permission::VenueEdit,
        Some(&Subject::creators(&venue.creator_ids)),
    )?;
    Ok(venue)
}

/// A parent named by a payload `field` (floor → venue, room → floor, booth → room), given as the
/// id of its venue (`None` when the parent does not exist): `validators.not_found` on `field`,
/// then `forbidden` unless the user may edit that venue (OQ-004).
pub fn check_editable_parent(
    conn: &Connection,
    ctx: &Ctx,
    venue_id: Option<String>,
    field: &str,
) -> AppResult<()> {
    let venue_id = venue_id
        .ok_or_else(|| AppError::validation(vec![Violation::new(field, "validators.not_found")]))?;
    deny_unless(conn, ctx, Permission::VenueEdit, &venue_id)
}

/// `payload` of `create_venue` / `update_venue`.
pub struct VenueInput {
    pub name: String,
    pub address1: Option<String>,
    pub address2: Option<String>,
    pub state: Option<String>,
    pub zip_code: Option<String>,
    pub city: Option<String>,
    pub country: Option<String>,
    pub latitude: Option<String>,
    pub longitude: Option<String>,
    pub contact_name: Option<String>,
    pub contact_email: Option<String>,
    pub contact_phone: Option<String>,
    /// `None` = `map_image` absent from the payload: keep the current map (update only).
    pub map: Option<Option<MapImage>>,
    /// `None` = keep the current creators (update).
    pub creator_ids: Option<Vec<String>>,
    /// `None` = leave the floors untouched (layout, `floors.rs`).
    pub floors: Option<Vec<NestedFloor>>,
}

impl VenueInput {
    pub fn from_payload(conn: &Connection, user: &CurrentUser, payload: &Value) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let v = &mut violations;
        let name = required_text(&payload, "name", v, None)?;
        let mut input = VenueInput {
            name,
            address1: nullable_text(&payload, "address1", v)?,
            address2: nullable_text(&payload, "address2", v)?,
            state: nullable_text(&payload, "state", v)?,
            zip_code: nullable_text(&payload, "zip_code", v)?,
            city: nullable_text(&payload, "city", v)?,
            country: nullable_text(&payload, "country", v)?,
            latitude: nullable_text(&payload, "latitude", v)?,
            longitude: nullable_text(&payload, "longitude", v)?,
            contact_name: nullable_text(&payload, "contact_name", v)?,
            contact_email: nullable_text(&payload, "contact_email", v)?,
            contact_phone: nullable_text(&payload, "contact_phone", v)?,
            map: None,
            creator_ids: None,
            floors: None,
        };
        validate_email("contact_email", input.contact_email.as_deref(), v);
        if payload.has("map_image") {
            let image = payload.optional_string("map_image")?;
            let width = payload.optional_integer("map_width")?;
            let height = payload.optional_integer("map_height")?;
            input.map = Some(validate_map_image(image.as_deref(), width, height, v));
        }
        input.floors = floors::read_nested(&payload, v)?;
        if payload.has("creator_ids") {
            let ids = payload.string_list("creator_ids", None)?;
            input.creator_ids = Some(users::resolve_creator_ids(conn, user, &ids, v)?);
        }
        collect(violations)?;
        Ok(input)
    }
}

/// `create_venue`: a non-admin author owns the venue they create (like events and activities;
/// the legacy Venue controller forgot it, OQ-003).
pub fn create(
    conn: &Connection,
    ctx: &Ctx,
    user: &CurrentUser,
    input: VenueInput,
) -> AppResult<LayoutSaveResult<Venue>> {
    let id = new_id();
    let now = format_db_datetime(&ctx.now);
    let map = input.map.clone().flatten();
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "INSERT INTO venues (id, name, address1, address2, state, zip_code, city, country,
             latitude, longitude, contact_name, contact_email, contact_phone,
             map_image, map_width, map_height, map_mime_type, created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14, ?15, ?16, ?17, ?18, ?18)",
        params![
            id,
            input.name,
            input.address1,
            input.address2,
            input.state,
            input.zip_code,
            input.city,
            input.country,
            input.latitude,
            input.longitude,
            input.contact_name,
            input.contact_email,
            input.contact_phone,
            map.as_ref().map(|m| &m.image),
            map.as_ref().map(|m| m.width),
            map.as_ref().map(|m| m.height),
            map.as_ref().map(|m| &m.mime_type),
            now,
        ],
    )?;
    let creators = input.creator_ids.clone().unwrap_or_else(|| {
        if is_admin(Some(user)) {
            Vec::new()
        } else {
            vec![user.id.clone()]
        }
    });
    set_creators(&tx, &id, &creators)?;
    let mut kept = Vec::new();
    if let Some(nested) = &input.floors {
        floors::check_nested(&tx, None, nested)?;
        floors::sync(&tx, &id, nested, &mut kept)?;
    }
    tx.commit()?;
    Ok(LayoutSaveResult {
        entity: find(conn, &id)?,
        kept,
    })
}

/// `update_venue`: the map is kept when `map_image` is absent, the creators when `creator_ids` is.
pub fn update(
    conn: &Connection,
    ctx: &Ctx,
    venue: &Venue,
    input: VenueInput,
) -> AppResult<LayoutSaveResult<Venue>> {
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "UPDATE venues SET name = ?1, address1 = ?2, address2 = ?3, state = ?4, zip_code = ?5,
             city = ?6, country = ?7, latitude = ?8, longitude = ?9, contact_name = ?10,
             contact_email = ?11, contact_phone = ?12, updated_at = ?13
         WHERE id = ?14",
        params![
            input.name,
            input.address1,
            input.address2,
            input.state,
            input.zip_code,
            input.city,
            input.country,
            input.latitude,
            input.longitude,
            input.contact_name,
            input.contact_email,
            input.contact_phone,
            format_db_datetime(&ctx.now),
            venue.id,
        ],
    )?;
    if let Some(map) = &input.map {
        tx.execute(
            "UPDATE venues SET map_image = ?1, map_width = ?2, map_height = ?3, map_mime_type = ?4
             WHERE id = ?5",
            params![
                map.as_ref().map(|m| &m.image),
                map.as_ref().map(|m| m.width),
                map.as_ref().map(|m| m.height),
                map.as_ref().map(|m| &m.mime_type),
                venue.id,
            ],
        )?;
    }
    if let Some(creators) = &input.creator_ids {
        set_creators(&tx, &venue.id, creators)?;
    }
    let mut kept = Vec::new();
    if let Some(nested) = &input.floors {
        floors::check_nested(&tx, Some(&venue.id), nested)?;
        floors::sync(&tx, &venue.id, nested, &mut kept)?;
    }
    tx.commit()?;
    Ok(LayoutSaveResult {
        entity: find(conn, &venue.id)?,
        kept,
    })
}

fn set_creators(conn: &Connection, venue_id: &str, user_ids: &[String]) -> AppResult<()> {
    conn.execute("DELETE FROM venue_creators WHERE venue_id = ?1", [venue_id])?;
    for user_id in user_ids {
        conn.execute(
            "INSERT INTO venue_creators (venue_id, user_id) VALUES (?1, ?2)",
            [venue_id, user_id],
        )?;
    }
    Ok(())
}

/// `delete_venue`: refused while floors or events use the venue (BR-054, Q-23).
pub fn delete(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<()> {
    let venue = find(conn, id)?;
    deny_unless_granted(
        ctx,
        Permission::VenueDelete,
        Some(&Subject::creators(&venue.creator_ids)),
    )?;
    let floors = count(
        conn,
        "SELECT COUNT(*) FROM floors WHERE venue_id = ?1",
        [id],
    )?;
    let events = count(
        conn,
        "SELECT COUNT(*) FROM events WHERE venue_id = ?1",
        [id],
    )?;
    if floors + events > 0 {
        return Err(AppError::has_dependents(vec![
            DeleteBlocker::new(DependentKind::Floor, floors),
            DeleteBlocker::new(DependentKind::Event, events),
        ]));
    }
    conn.execute("DELETE FROM venues WHERE id = ?1", [id])?;
    Ok(())
}

/// `copy_venue` (BR-038): copies a venue with its floors, rooms and booths (new ids), its
/// creators and its map, under the name `name` (required). Events and time slots are not copied.
pub fn copy(conn: &Connection, ctx: &Ctx, venue: &Venue, name: Option<&str>) -> AppResult<Venue> {
    let mut violations = Vec::new();
    let name = required_text_value("name", name.unwrap_or(""), &mut violations, None);
    collect(violations)?;

    let copy_id = new_id();
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "INSERT INTO venues (id, name, address1, address2, state, zip_code, city, country,
             latitude, longitude, contact_name, contact_email, contact_phone,
             map_image, map_width, map_height, map_mime_type, created_at, updated_at)
         SELECT ?1, ?2, address1, address2, state, zip_code, city, country,
             latitude, longitude, contact_name, contact_email, contact_phone,
             map_image, map_width, map_height, map_mime_type, ?3, ?3
         FROM venues WHERE id = ?4",
        params![copy_id, name, format_db_datetime(&ctx.now), venue.id],
    )?;
    tx.execute(
        "INSERT INTO venue_creators (venue_id, user_id)
         SELECT ?1, user_id FROM venue_creators WHERE venue_id = ?2",
        [&copy_id, &venue.id],
    )?;
    let floor_ids = all(
        &tx,
        "SELECT id FROM floors WHERE venue_id = ?1 ORDER BY rowid",
        [&venue.id],
        |r| r.get::<_, String>(0),
    )?;
    for floor_id in floor_ids {
        let floor_copy = new_id();
        tx.execute(
            "INSERT INTO floors (id, name, venue_id) SELECT ?1, name, ?2 FROM floors WHERE id = ?3",
            [&floor_copy, &copy_id, &floor_id],
        )?;
        let room_ids = all(
            &tx,
            "SELECT id FROM rooms WHERE floor_id = ?1 ORDER BY rowid",
            [&floor_id],
            |r| r.get::<_, String>(0),
        )?;
        for room_id in room_ids {
            let room_copy = new_id();
            tx.execute(
                "INSERT INTO rooms (id, name, floor_id) SELECT ?1, name, ?2 FROM rooms WHERE id = ?3",
                [&room_copy, &floor_copy, &room_id],
            )?;
            let booth_ids = all(
                &tx,
                "SELECT id FROM booths WHERE room_id = ?1 ORDER BY rowid",
                [&room_id],
                |r| r.get::<_, String>(0),
            )?;
            for booth_id in booth_ids {
                tx.execute(
                    "INSERT INTO booths (id, name, max_number_of_participants, available_equipment,
                         allow_attendee_registration, room_id)
                     SELECT ?1, name, max_number_of_participants, available_equipment,
                         allow_attendee_registration, ?2
                     FROM booths WHERE id = ?3",
                    [&new_id(), &room_copy, &booth_id],
                )?;
            }
        }
    }
    tx.commit()?;
    find(conn, &copy_id)
}

/// `list_venue_options`: venues the user can edit (admin: all), by name.
pub fn options(conn: &Connection, user: &CurrentUser) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT v.id, v.name FROM venues v
         WHERE ?1 IS NULL OR EXISTS (SELECT 1 FROM venue_creators c WHERE c.venue_id = v.id AND c.user_id = ?1)
         ORDER BY v.name COLLATE NOCASE, v.id",
        [owner_scope(user)],
        Ref::from_row,
    )
}
