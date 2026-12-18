//! Events (ADM-003): port of `src/lib/backend/commands/events.ts` (legacy `src/Entity/Event.php`,
//! `EventVoter.php`). Time slots and scheduled activities use the creators of their event.

use chrono::{Duration, NaiveDateTime};
use rusqlite::{params, Connection, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::users::{self, CurrentUser};
use crate::entities::venues;
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{DateTimeString, DeleteBlocker, DependentKind, Id, Paginated, Ref};
use crate::permissions::{deny_unless_granted, owner_scope, Permission, Subject};
use crate::slug::{slugify, unique_slug};
use crate::sql::{all, api_datetime, count, exists, format_db_datetime, new_id, one, split_ids};
use crate::validation::{
    collect, js_trim, nullable_text, required_datetime, required_id, required_text,
    validate_date_range, validate_email,
};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Event {
    pub id: Id,
    pub name: String,
    pub slug: String,
    pub description: String,
    pub is_online_event: bool,
    pub allow_activity_registration: bool,
    pub allow_attendee_registration: bool,
    pub locale: Option<String>,
    pub url: Option<String>,
    pub contact_name: Option<String>,
    pub contact_email: Option<String>,
    pub contact_phone: Option<String>,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub is_published: bool,
    /// V-01 (docs/VOLUNTEERS.md): the public volunteer registration form is open.
    pub allow_volunteer_registration: bool,
    pub venue_id: Id,
    pub venue_name: String,
    pub creator_ids: Vec<Id>,
    /// Creators with `name = "username (email)"`, sorted by username.
    pub creators: Vec<Ref>,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

impl Event {
    pub fn subject(&self) -> Subject {
        Subject::creators(&self.creator_ids)
    }
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "e.name COLLATE NOCASE"),
        ("starts_at", "e.starts_at"),
        ("ends_at", "e.ends_at"),
        ("created_at", "e.created_at"),
    ],
    default: ("starts_at", "desc"),
    tie_breaker: "e.id",
};

const SELECT: &str = "SELECT e.id, e.name, e.slug, e.description, e.is_online_event,
        e.allow_activity_registration, e.allow_attendee_registration, e.is_published,
        e.allow_volunteer_registration, e.locale,
        e.url, e.contact_name, e.contact_email, e.contact_phone, e.starts_at, e.ends_at,
        e.venue_id, v.name AS venue_name, e.created_at, e.updated_at,
        (SELECT GROUP_CONCAT(c.user_id) FROM event_creators c WHERE c.event_id = e.id) AS creator_ids
    FROM events e JOIN venues v ON v.id = e.venue_id";

fn to_event(row: &Row) -> rusqlite::Result<Event> {
    Ok(Event {
        id: row.get("id")?,
        name: row.get("name")?,
        slug: row.get("slug")?,
        description: row
            .get::<_, Option<String>>("description")?
            .unwrap_or_default(),
        is_online_event: row.get("is_online_event")?,
        allow_activity_registration: row.get("allow_activity_registration")?,
        allow_attendee_registration: row.get("allow_attendee_registration")?,
        is_published: row.get("is_published")?,
        allow_volunteer_registration: row.get("allow_volunteer_registration")?,
        locale: row.get("locale")?,
        url: row.get("url")?,
        contact_name: row.get("contact_name")?,
        contact_email: row.get("contact_email")?,
        contact_phone: row.get("contact_phone")?,
        starts_at: api_datetime(row, "starts_at")?,
        ends_at: api_datetime(row, "ends_at")?,
        venue_id: row.get("venue_id")?,
        venue_name: row.get("venue_name")?,
        creator_ids: split_ids(row.get("creator_ids")?),
        creators: Vec::new(),
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

fn creators(conn: &Connection, event_id: &str) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT u.id, u.username, u.email FROM event_creators c JOIN users u ON u.id = c.user_id
         WHERE c.event_id = ?1 ORDER BY u.username COLLATE NOCASE, u.id",
        [event_id],
        users::label_ref,
    )
}

/// `list_events`: the events the user created (admin: all), with their creators (Q-14).
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
) -> AppResult<Paginated<Event>> {
    let mut page = paginate(
        conn,
        &format!(
            "{SELECT}
             WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = e.id AND c.user_id = ?1))
               AND search_match(?2, e.name, e.slug, v.name)"
        ),
        params![owner_scope(user), list.search],
        list,
        to_event,
    )?;
    for event in &mut page.items {
        event.creators = creators(conn, &event.id)?;
    }
    Ok(page)
}

/// The event `id` with its creators, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<Event> {
    let mut event = one(conn, &format!("{SELECT} WHERE e.id = ?1"), [id], to_event)?;
    event.creators = creators(conn, id)?;
    Ok(event)
}

/// The event, if the user has `permission` on it (`not_found`, then `forbidden`).
pub fn find_granted(
    conn: &Connection,
    ctx: &Ctx,
    permission: Permission,
    id: &str,
) -> AppResult<Event> {
    let event = find(conn, id)?;
    deny_unless_granted(ctx, permission, Some(&event.subject()))?;
    Ok(event)
}

/// `forbidden` unless the user has `permission` on the event `event_id` (time slots, schedules).
pub fn deny_unless(
    conn: &Connection,
    ctx: &Ctx,
    permission: Permission,
    event_id: &str,
) -> AppResult<()> {
    let subject = Subject::creators(&creator_ids(conn, event_id)?);
    deny_unless_granted(ctx, permission, Some(&subject))?;
    Ok(())
}

/// Ids of the creators of an event.
pub fn creator_ids(conn: &Connection, event_id: &str) -> AppResult<Vec<String>> {
    let ids: Option<String> = conn.query_row(
        "SELECT GROUP_CONCAT(user_id) FROM event_creators WHERE event_id = ?1",
        [event_id],
        |r| r.get(0),
    )?;
    Ok(split_ids(ids))
}

/// `payload` of `create_event` / `update_event`.
pub struct EventInput {
    pub name: String,
    pub description: String,
    pub is_online_event: bool,
    pub allow_activity_registration: bool,
    pub allow_attendee_registration: bool,
    pub is_published: bool,
    pub allow_volunteer_registration: bool,
    pub locale: Option<String>,
    pub url: Option<String>,
    pub contact_name: Option<String>,
    pub contact_email: Option<String>,
    pub contact_phone: Option<String>,
    pub starts_at: Option<String>,
    pub ends_at: Option<String>,
    pub venue_id: String,
    pub creator_ids: Vec<String>,
}

impl EventInput {
    /// Reads and validates the payload. The venue must exist, and be one the user can see when it
    /// is chosen (OQ-004; `current_venue_id`: the venue of the updated event).
    pub fn from_payload(
        conn: &Connection,
        ctx: &Ctx,
        payload: &Value,
        current_venue_id: Option<&str>,
    ) -> AppResult<Self> {
        let user = ctx.user()?;
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let v = &mut violations;
        let name = required_text(&payload, "name", v, None)?;
        let description =
            js_trim(&payload.optional_string("description")?.unwrap_or_default()).to_string();
        let venue_id = required_id(&payload, "venue_id", v)?;
        let starts_at = required_datetime(&payload, "starts_at", v)?;
        let ends_at = required_datetime(&payload, "ends_at", v)?;
        validate_date_range(starts_at.as_deref(), ends_at.as_deref(), v);
        // BR-051 defaults.
        let is_online_event = payload.boolean("is_online_event", Some(false))?;
        let allow_activity_registration =
            payload.boolean("allow_activity_registration", Some(true))?;
        let allow_attendee_registration =
            payload.boolean("allow_attendee_registration", Some(true))?;
        let is_published = payload.boolean("is_published", Some(false))?;
        // V-01: closed unless explicitly opened (BR-051 default).
        let allow_volunteer_registration =
            payload.boolean("allow_volunteer_registration", Some(false))?;
        let locale = nullable_text(&payload, "locale", v)?;
        let url = nullable_text(&payload, "url", v)?;
        let contact_name = nullable_text(&payload, "contact_name", v)?;
        let contact_email = nullable_text(&payload, "contact_email", v)?;
        let contact_phone = nullable_text(&payload, "contact_phone", v)?;
        validate_email("contact_email", contact_email.as_deref(), v);
        // `Assert\Locale`, restricted to the application locales.
        if locale.as_deref().is_some_and(|l| l != "fr" && l != "en") {
            v.push(Violation::new("locale", "validators.locale_invalid"));
        }
        if !venue_id.is_empty() && !exists(conn, "SELECT 1 FROM venues WHERE id = ?1", [&venue_id])?
        {
            v.push(Violation::new("venue_id", "validators.not_found"));
        }
        let ids = payload.string_list("creator_ids", Some(Vec::new()))?;
        let creator_ids = users::resolve_creator_ids(conn, user, &ids, v)?;
        collect(violations)?;
        if current_venue_id != Some(venue_id.as_str()) {
            venues::deny_unless(conn, ctx, Permission::VenueView, &venue_id)?;
        }
        Ok(EventInput {
            name,
            description,
            is_online_event,
            allow_activity_registration,
            allow_attendee_registration,
            is_published,
            allow_volunteer_registration,
            locale,
            url,
            contact_name,
            contact_email,
            contact_phone,
            starts_at,
            ends_at,
            venue_id,
            creator_ids,
        })
    }
}

/// `create_event`, with a unique slug made from its name (BR-005).
pub fn create(conn: &Connection, ctx: &Ctx, input: EventInput) -> AppResult<Event> {
    let id = new_id();
    let tx = conn.unchecked_transaction()?;
    let slug = unique_slug(&slugify(&input.name), |candidate| {
        exists(&tx, "SELECT 1 FROM events WHERE slug = ?1", [candidate])
    })?;
    tx.execute(
        "INSERT INTO events (id, slug, name, description, is_online_event,
             allow_activity_registration, allow_attendee_registration, is_published, locale, url,
             contact_name, contact_email, contact_phone, starts_at, ends_at, venue_id,
             created_at, updated_at, allow_volunteer_registration)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14, ?15, ?16, ?17, ?17, ?18)",
        params![
            id,
            slug,
            input.name,
            input.description,
            input.is_online_event,
            input.allow_activity_registration,
            input.allow_attendee_registration,
            input.is_published,
            input.locale,
            input.url,
            input.contact_name,
            input.contact_email,
            input.contact_phone,
            input.starts_at,
            input.ends_at,
            input.venue_id,
            format_db_datetime(&ctx.now),
            input.allow_volunteer_registration,
        ],
    )?;
    set_creators(&tx, &id, &input.creator_ids)?;
    tx.commit()?;
    find(conn, &id)
}

/// `update_event`: the venue cannot change once the event has time slots. BR-005 (SPEC D-5): like
/// the legacy Gedmo `updatable` slug, a new name gives a new slug, unique among the other events.
pub fn update(conn: &Connection, ctx: &Ctx, event: &Event, input: EventInput) -> AppResult<Event> {
    if input.venue_id != event.venue_id
        && count(
            conn,
            "SELECT COUNT(*) FROM time_slots WHERE event_id = ?1",
            [&event.id],
        )? > 0
    {
        return Err(AppError::validation(vec![Violation::new(
            "venue_id",
            "validators.cannot_change",
        )]));
    }
    let tx = conn.unchecked_transaction()?;
    let slug = if input.name == event.name {
        event.slug.clone()
    } else {
        unique_slug(&slugify(&input.name), |candidate| {
            exists(
                &tx,
                "SELECT 1 FROM events WHERE slug = ?1 AND id <> ?2",
                [candidate, event.id.as_str()],
            )
        })?
    };
    tx.execute(
        "UPDATE events SET slug = ?1, name = ?2, description = ?3, is_online_event = ?4,
             allow_activity_registration = ?5, allow_attendee_registration = ?6,
             is_published = ?7, locale = ?8, url = ?9, contact_name = ?10, contact_email = ?11,
             contact_phone = ?12, starts_at = ?13, ends_at = ?14, venue_id = ?15, updated_at = ?16,
             allow_volunteer_registration = ?18
         WHERE id = ?17",
        params![
            slug,
            input.name,
            input.description,
            input.is_online_event,
            input.allow_activity_registration,
            input.allow_attendee_registration,
            input.is_published,
            input.locale,
            input.url,
            input.contact_name,
            input.contact_email,
            input.contact_phone,
            input.starts_at,
            input.ends_at,
            input.venue_id,
            format_db_datetime(&ctx.now),
            event.id,
            input.allow_volunteer_registration,
        ],
    )?;
    set_creators(&tx, &event.id, &input.creator_ids)?;
    tx.commit()?;
    find(conn, &event.id)
}

fn set_creators(conn: &Connection, event_id: &str, user_ids: &[String]) -> AppResult<()> {
    conn.execute("DELETE FROM event_creators WHERE event_id = ?1", [event_id])?;
    for user_id in user_ids {
        conn.execute(
            "INSERT INTO event_creators (event_id, user_id) VALUES (?1, ?2)",
            [event_id, user_id],
        )?;
    }
    Ok(())
}

/// `delete_event`: refused while the event has time slots (Q-23).
pub fn delete(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<()> {
    find_granted(conn, ctx, Permission::EventDelete, id)?;
    let slots = count(
        conn,
        "SELECT COUNT(*) FROM time_slots WHERE event_id = ?1",
        [id],
    )?;
    // docs/VOLUNTEERS.md C.1: the volunteer module blocks too, after the time slots.
    let teams = count(
        conn,
        "SELECT COUNT(*) FROM volunteer_teams WHERE event_id = ?1",
        [id],
    )?;
    let volunteers = count(
        conn,
        "SELECT COUNT(*) FROM volunteers WHERE event_id = ?1",
        [id],
    )?;
    let blocking: Vec<DeleteBlocker> = [
        (DependentKind::TimeSlot, slots),
        (DependentKind::VolunteerTeam, teams),
        (DependentKind::Volunteer, volunteers),
    ]
    .into_iter()
    .filter(|(_, n)| *n > 0)
    .map(|(kind, n)| DeleteBlocker::new(kind, n))
    .collect();
    if !blocking.is_empty() {
        return Err(AppError::has_dependents(blocking));
    }
    conn.execute("DELETE FROM events WHERE id = ?1", [id])?;
    Ok(())
}

/// BR-022: an event is upcoming when it starts after yesterday 00:00 (local clock).
pub fn upcoming_threshold(now: &NaiveDateTime) -> String {
    format_db_datetime(
        &(now.date() - Duration::days(1))
            .and_hms_opt(0, 0, 0)
            .unwrap_or_default(),
    )
}

/// `list_upcoming_events`: upcoming events the user created (admin: all), by start date (ADM-015).
pub fn upcoming(conn: &Connection, user: &CurrentUser, now: &NaiveDateTime) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT e.id, e.name FROM events e
         WHERE e.starts_at >= ?1
           AND (?2 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = e.id AND c.user_id = ?2))
         ORDER BY e.starts_at, e.name COLLATE NOCASE, e.id",
        params![upcoming_threshold(now), owner_scope(user)],
        Ref::from_row,
    )
}

/// `list_event_options`: events the user can edit (admin: all), latest first.
pub fn options(conn: &Connection, user: &CurrentUser) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT e.id, e.name FROM events e
         WHERE ?1 IS NULL OR EXISTS (SELECT 1 FROM event_creators c WHERE c.event_id = e.id AND c.user_id = ?1)
         ORDER BY e.starts_at DESC, e.name COLLATE NOCASE, e.id",
        [owner_scope(user)],
        Ref::from_row,
    )
}
