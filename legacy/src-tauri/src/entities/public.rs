//! Public site (PUB-001..PUB-007): port of `src/lib/backend/commands/public.ts`.
//!
//! Decisions: OQ-010 unpublished events are hidden (`not_found`); OQ-015 event days = every date
//! from start to end; OQ-026 proposals refused when the event does not allow them; D-4 on the local
//! targets every activity is selectable and `email` is ignored; OQ-017 `number_of_attendees` ≥ 1.
//! The anonymous branch (BR-030 / OQ-018 / OQ-019) is ported too, for parity with the TS backend.
//! Form-level violations use `field: ""`.

use chrono::{Duration, NaiveDate};
use rusqlite::{Connection, OptionalExtension, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::activities::{self, ActivityInput};
use crate::entities::attendees::{self, Attendee};
use crate::entities::events::upcoming_threshold;
use crate::entities::scheduled_activities::{self, ScheduledActivity};
use crate::entities::users;
use crate::error::{AppError, AppResult, ErrorCode, Violation};
use crate::models::{DateTimeString, Equipment, Id, Ref};
use crate::sql::{all, db_to_api_datetime, exists, one};
use crate::validation::{
    collect, integer_at_least, is_valid_email, js_trim, optional_id, optional_positive_integer,
    required_text, with_prefix,
};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicEventSummary {
    pub id: Id,
    pub name: String,
    pub slug: String,
    /// Raw description (PUB-002 strips tags and truncates it).
    pub description: String,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub venue_name: String,
    pub venue_city: Option<String>,
    /// Non-empty address parts joined with ", " (OQ-030), `""` when none.
    pub venue_address: String,
    pub is_online_event: bool,
    pub allow_activity_registration: bool,
    pub allow_attendee_registration: bool,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicVenue {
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
    pub map_image: Option<String>,
    pub map_width: Option<i64>,
    pub map_height: Option<i64>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicScheduledActivity {
    pub id: Id,
    pub activity_id: Id,
    pub activity_name: String,
    pub activity_description: String,
    pub max_number_of_participants: Option<i64>,
    pub state: String,
    pub attendees_count: i64,
    /// BR-019: accepted, event and booth allow attendee registration.
    pub can_be_registered_to: bool,
    /// The current user already registered to it (BR-031).
    pub user_registered: bool,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicTimeSlot {
    pub id: Id,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub booth_id: Id,
    pub booth_name: String,
    pub room_id: Id,
    pub room_name: String,
    pub floor_id: Id,
    pub floor_name: String,
    pub closed_for_planning: bool,
    /// The accepted activity, `None` for an open slot (PUB-004).
    pub accepted_activity: Option<PublicScheduledActivity>,
    /// Not closed and the event allows proposals (OQ-026).
    pub can_submit_activity: bool,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicRoom {
    pub id: Id,
    pub name: String,
    pub time_slots: Vec<PublicTimeSlot>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicFloor {
    pub id: Id,
    pub name: String,
    pub rooms: Vec<PublicRoom>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicDay {
    /// `YYYY-MM-DD`.
    pub date: String,
    pub floors: Vec<PublicFloor>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicEventView {
    pub event: PublicEventSummary,
    pub venue: PublicVenue,
    pub days: Vec<PublicDay>,
}

/// `get_public_time_slot` (PUB-007 page).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicTimeSlotPage {
    pub time_slot: PublicTimeSlot,
    pub event: PublicEventSummary,
    pub my_activities: Vec<Ref>,
}

/// `get_public_scheduled_activity` (PUB-006 page).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct PublicScheduledActivityPage {
    pub scheduled_activity: PublicScheduledActivity,
    pub time_slot: PublicTimeSlot,
    pub event: PublicEventSummary,
    pub already_registered: bool,
}

// ---------------------------------------------------------------------------------------------
// Events

const EVENT_SELECT: &str = "SELECT e.id, e.name, e.slug, e.description, e.starts_at, e.ends_at,
        e.is_online_event, e.allow_activity_registration, e.allow_attendee_registration,
        e.venue_id, v.name AS venue_name, v.city, v.address1, v.address2, v.zip_code, v.state,
        v.country
    FROM events e JOIN venues v ON v.id = e.venue_id";

fn to_summary(row: &Row) -> rusqlite::Result<PublicEventSummary> {
    // OQ-030: the non-empty address parts joined with ", ".
    let mut address = Vec::new();
    for column in [
        "address1", "address2", "zip_code", "city", "state", "country",
    ] {
        if let Some(part) = row.get::<_, Option<String>>(column)? {
            let part = js_trim(&part).to_string();
            if !part.is_empty() {
                address.push(part);
            }
        }
    }
    Ok(PublicEventSummary {
        id: row.get("id")?,
        name: row.get("name")?,
        slug: row.get("slug")?,
        description: row
            .get::<_, Option<String>>("description")?
            .unwrap_or_default(),
        starts_at: db_to_api_datetime(&row.get::<_, String>("starts_at")?),
        ends_at: db_to_api_datetime(&row.get::<_, String>("ends_at")?),
        venue_name: row.get("venue_name")?,
        venue_city: row.get("city")?,
        venue_address: address.join(", "),
        is_online_event: row.get("is_online_event")?,
        allow_activity_registration: row.get("allow_activity_registration")?,
        allow_attendee_registration: row.get("allow_attendee_registration")?,
    })
}

/// `list_public_events` (PUB-002): upcoming (BR-022) and published (OQ-010) events, by date.
pub fn events(conn: &Connection, ctx: &Ctx) -> AppResult<Vec<PublicEventSummary>> {
    all(
        conn,
        &format!(
            "{EVENT_SELECT} WHERE e.is_published = 1 AND e.starts_at >= ?1
             ORDER BY e.starts_at, e.name COLLATE NOCASE, e.id"
        ),
        [upcoming_threshold(&ctx.now)],
        to_summary,
    )
}

/// The summary of a published event (`not_found` for an unknown or unpublished id).
pub fn published_event(conn: &Connection, event_id: &str) -> AppResult<PublicEventSummary> {
    one(
        conn,
        &format!("{EVENT_SELECT} WHERE e.id = ?1 AND e.is_published = 1"),
        [event_id],
        to_summary,
    )
}

/// The summary of a published event (`not_found` for an unknown or unpublished slug).
pub fn published_event_by_slug(conn: &Connection, slug: &str) -> AppResult<PublicEventSummary> {
    one(
        conn,
        &format!("{EVENT_SELECT} WHERE e.slug = ?1 AND e.is_published = 1"),
        [slug],
        to_summary,
    )
}

/// BR-020 with OQ-015: dates `YYYY-MM-DD` from the start date to the end date, inclusive.
pub fn event_days(starts_at: &str, ends_at: &str) -> Vec<String> {
    let parse =
        |s: &str| NaiveDate::parse_from_str(s.get(..10).unwrap_or_default(), "%Y-%m-%d").ok();
    let (Some(first), Some(last)) = (parse(starts_at), parse(ends_at)) else {
        return Vec::new();
    };
    (0..3660)
        .map(|i| first + Duration::days(i))
        .take_while(|d| *d <= last)
        .map(|d| d.format("%Y-%m-%d").to_string())
        .collect()
}

/// `get_public_event` (PUB-004): the event page (BR-018, BR-020, BR-021).
pub fn event_view(conn: &Connection, ctx: &Ctx, slug: &str) -> AppResult<PublicEventView> {
    let (event, venue_id) = one(
        conn,
        &format!("{EVENT_SELECT} WHERE e.slug = ?1 AND e.is_published = 1"),
        [slug],
        |row| Ok((to_summary(row)?, row.get::<_, String>("venue_id")?)),
    )?;
    let venue = one(
        conn,
        "SELECT id, name, address1, address2, state, zip_code, city, country, latitude,
                longitude, map_image, map_width, map_height
         FROM venues WHERE id = ?1",
        [&venue_id],
        |r| {
            Ok(PublicVenue {
                id: r.get("id")?,
                name: r.get("name")?,
                address1: r.get("address1")?,
                address2: r.get("address2")?,
                state: r.get("state")?,
                zip_code: r.get("zip_code")?,
                city: r.get("city")?,
                country: r.get("country")?,
                latitude: r.get("latitude")?,
                longitude: r.get("longitude")?,
                map_image: r.get("map_image")?,
                map_width: r.get("map_width")?,
                map_height: r.get("map_height")?,
            })
        },
    )?;
    // DB order of `EventRepository::findForPublicView`, then by start date (BR-021).
    let slots = all(
        conn,
        &format!(
            "{SLOT_SELECT} WHERE ts.event_id = ?1 ORDER BY ts.starts_at, b.name, r.name, f.name, ts.id"
        ),
        [&event.id],
        SlotRow::from_row,
    )?;
    let user_id = ctx.user.as_ref().map(|u| u.id.as_str());
    let mut shown = Vec::new();
    for slot in slots {
        let accepted = accepted_activity(conn, &slot, user_id)?;
        // BR-018 (`TimeSlot::canBeShownToPublic`).
        if accepted.is_some() || (slot.is_open && slot.allow_activity_registration) {
            shown.push((slot, accepted));
        }
    }

    let days = event_days(&event.starts_at, &event.ends_at)
        .into_iter()
        .map(|date| {
            let mut floors: Vec<PublicFloor> = Vec::new();
            for (slot, accepted) in &shown {
                if slot.starts_at.get(..10) != Some(date.as_str()) {
                    continue;
                }
                if !floors.iter().any(|f| f.id == slot.floor_id) {
                    floors.push(PublicFloor {
                        id: slot.floor_id.clone(),
                        name: slot.floor_name.clone(),
                        rooms: Vec::new(),
                    });
                }
                let Some(floor) = floors.iter_mut().find(|f| f.id == slot.floor_id) else {
                    continue;
                };
                if !floor.rooms.iter().any(|r| r.id == slot.room_id) {
                    floor.rooms.push(PublicRoom {
                        id: slot.room_id.clone(),
                        name: slot.room_name.clone(),
                        time_slots: Vec::new(),
                    });
                }
                if let Some(room) = floor.rooms.iter_mut().find(|r| r.id == slot.room_id) {
                    room.time_slots.push(slot.public(accepted.clone()));
                }
            }
            PublicDay { date, floors }
        })
        .collect();
    Ok(PublicEventView { event, venue, days })
}

// ---------------------------------------------------------------------------------------------
// Time slots and accepted activities

/// `closed_for_planning` (BR-017): not open, or an accepted schedule.
const SLOT_SELECT: &str = "SELECT ts.id, ts.starts_at, ts.ends_at, ts.is_open, ts.event_id,
        ts.booth_id, b.name AS booth_name, b.allow_attendee_registration AS booth_allows_attendees,
        r.id AS room_id, r.name AS room_name, f.id AS floor_id, f.name AS floor_name,
        (ts.is_open = 0 OR EXISTS (SELECT 1 FROM scheduled_activities sa
            WHERE sa.time_slot_id = ts.id AND sa.state = 'accepted')) AS closed_for_planning,
        e.allow_activity_registration, e.allow_attendee_registration
    FROM time_slots ts JOIN events e ON e.id = ts.event_id JOIN booths b ON b.id = ts.booth_id
         JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id";

/// A time slot with what the public pages need to know about its event and booth.
struct SlotRow {
    id: String,
    /// DB datetimes.
    starts_at: String,
    ends_at: String,
    is_open: bool,
    event_id: String,
    booth_id: String,
    booth_name: String,
    booth_allows_attendees: bool,
    room_id: String,
    room_name: String,
    floor_id: String,
    floor_name: String,
    closed_for_planning: bool,
    allow_activity_registration: bool,
    allow_attendee_registration: bool,
}

impl SlotRow {
    fn from_row(row: &Row) -> rusqlite::Result<Self> {
        Ok(SlotRow {
            id: row.get("id")?,
            starts_at: row.get("starts_at")?,
            ends_at: row.get("ends_at")?,
            is_open: row.get("is_open")?,
            event_id: row.get("event_id")?,
            booth_id: row.get("booth_id")?,
            booth_name: row.get("booth_name")?,
            booth_allows_attendees: row.get("booth_allows_attendees")?,
            room_id: row.get("room_id")?,
            room_name: row.get("room_name")?,
            floor_id: row.get("floor_id")?,
            floor_name: row.get("floor_name")?,
            closed_for_planning: row.get("closed_for_planning")?,
            allow_activity_registration: row.get("allow_activity_registration")?,
            allow_attendee_registration: row.get("allow_attendee_registration")?,
        })
    }

    fn public(&self, accepted_activity: Option<PublicScheduledActivity>) -> PublicTimeSlot {
        PublicTimeSlot {
            id: self.id.clone(),
            starts_at: db_to_api_datetime(&self.starts_at),
            ends_at: db_to_api_datetime(&self.ends_at),
            booth_id: self.booth_id.clone(),
            booth_name: self.booth_name.clone(),
            room_id: self.room_id.clone(),
            room_name: self.room_name.clone(),
            floor_id: self.floor_id.clone(),
            floor_name: self.floor_name.clone(),
            closed_for_planning: self.closed_for_planning,
            accepted_activity,
            can_submit_activity: !self.closed_for_planning && self.allow_activity_registration,
        }
    }

    /// BR-019: an accepted schedule of this slot can take attendees.
    fn public_schedule(&self, row: &Row) -> rusqlite::Result<PublicScheduledActivity> {
        let state: String = row.get("state")?;
        Ok(PublicScheduledActivity {
            id: row.get("id")?,
            activity_id: row.get("activity_id")?,
            activity_name: row.get("activity_name")?,
            activity_description: row
                .get::<_, Option<String>>("activity_description")?
                .unwrap_or_default(),
            max_number_of_participants: row.get("max_number_of_participants")?,
            attendees_count: row.get("attendees_count")?,
            can_be_registered_to: state == "accepted"
                && self.allow_attendee_registration
                && self.booth_allows_attendees,
            user_registered: row.get("user_registered")?,
            state,
        })
    }
}

/// `?1` = the current user id (`''` for anonymous visitors).
const SCHEDULE_SELECT: &str = "SELECT sa.id, sa.state, a.id AS activity_id,
        a.name AS activity_name, a.description AS activity_description,
        a.max_number_of_participants,
        (SELECT COUNT(*) FROM attendees at WHERE at.scheduled_activity_id = sa.id) AS attendees_count,
        EXISTS (SELECT 1 FROM attendees at
            WHERE at.scheduled_activity_id = sa.id AND at.registered_by_id = ?1) AS user_registered
    FROM scheduled_activities sa JOIN activities a ON a.id = sa.activity_id";

/// The accepted schedule of a slot (the first by `updated_at` if there are several).
fn accepted_activity(
    conn: &Connection,
    slot: &SlotRow,
    user_id: Option<&str>,
) -> AppResult<Option<PublicScheduledActivity>> {
    Ok(conn
        .query_row(
            &format!(
                "{SCHEDULE_SELECT} WHERE sa.time_slot_id = ?2 AND sa.state = 'accepted'
                 ORDER BY sa.updated_at, sa.id LIMIT 1"
            ),
            [user_id.unwrap_or(""), &slot.id],
            |row| slot.public_schedule(row),
        )
        .optional()?)
}

/// A slot of a published event (`not_found` otherwise), its public form and its event.
fn published_slot(
    conn: &Connection,
    time_slot_id: &str,
    user_id: Option<&str>,
) -> AppResult<(SlotRow, PublicTimeSlot, PublicEventSummary)> {
    let row = one(
        conn,
        &format!("{SLOT_SELECT} WHERE ts.id = ?1 AND e.is_published = 1"),
        [time_slot_id],
        SlotRow::from_row,
    )?;
    let slot = row.public(accepted_activity(conn, &row, user_id)?);
    let event = published_event(conn, &row.event_id)?;
    Ok((row, slot, event))
}

/// Activities selectable in a proposal (BR-036): the activities the user created; local targets
/// (`tauri`, `demo`): every activity (D-4); none for anonymous visitors.
fn selectable_activities(conn: &Connection, ctx: &Ctx) -> AppResult<Vec<Ref>> {
    match &ctx.user {
        None => Ok(Vec::new()),
        Some(_) if ctx.mode.is_local() => activities::all_refs(conn),
        Some(user) => activities::of_user(conn, &user.id),
    }
}

/// `get_public_time_slot` (PUB-007 page).
pub fn time_slot_page(
    conn: &Connection,
    ctx: &Ctx,
    time_slot_id: &str,
) -> AppResult<PublicTimeSlotPage> {
    let user_id = ctx.user.as_ref().map(|u| u.id.as_str());
    let (_, time_slot, event) = published_slot(conn, time_slot_id, user_id)?;
    Ok(PublicTimeSlotPage {
        time_slot,
        event,
        my_activities: selectable_activities(conn, ctx)?,
    })
}

/// A schedule of a published slot, its slot and its event (`not_found` otherwise).
fn published_schedule(
    conn: &Connection,
    ctx: &Ctx,
    id: &str,
) -> AppResult<(PublicScheduledActivity, PublicTimeSlot, PublicEventSummary)> {
    let slot_id: String = one(
        conn,
        "SELECT time_slot_id FROM scheduled_activities WHERE id = ?1",
        [id],
        |r| r.get(0),
    )?;
    let user_id = ctx.user.as_ref().map(|u| u.id.as_str());
    let (row, slot, event) = published_slot(conn, &slot_id, user_id)?;
    let schedule = one(
        conn,
        &format!("{SCHEDULE_SELECT} WHERE sa.id = ?2"),
        [user_id.unwrap_or(""), id],
        |r| row.public_schedule(r),
    )?;
    Ok((schedule, slot, event))
}

/// `get_public_scheduled_activity` (PUB-006 page). F-18: only accepted schedules are public;
/// proposals answer `not_found` like an unknown id.
pub fn scheduled_activity_page(
    conn: &Connection,
    ctx: &Ctx,
    scheduled_activity_id: &str,
) -> AppResult<PublicScheduledActivityPage> {
    let (schedule, time_slot, event) = published_schedule(conn, ctx, scheduled_activity_id)?;
    if schedule.state != "accepted" {
        return Err(AppError::not_found());
    }
    Ok(PublicScheduledActivityPage {
        already_registered: schedule.user_registered,
        scheduled_activity: schedule,
        time_slot,
        event,
    })
}

// ---------------------------------------------------------------------------------------------
// Submitter of a public form (BR-030 with OQ-018/OQ-019/OQ-020)

/// Who submits a public form: the context user (id, account e-mail), or the account to create
/// for `email`.
pub enum Submitter {
    User { id: String, email: String },
    NewAccount { email: String },
}

/// The context user; for anonymous visitors, a new e-mail (blank, invalid, or already known →
/// violation on `email`; OQ-018 (D-3): no silent attachment to an existing account).
pub fn submitter(
    conn: &Connection,
    ctx: &Ctx,
    payload: &Args,
    violations: &mut Vec<Violation>,
) -> AppResult<Option<Submitter>> {
    if let Some(user) = &ctx.user {
        return Ok(Some(Submitter::User {
            id: user.id.clone(),
            email: user.email.clone(),
        }));
    }
    let email = js_trim(&payload.optional_string("email")?.unwrap_or_default()).to_string();
    let message = if email.is_empty() {
        "validators.email_blank"
    } else if !is_valid_email(&email) || email.encode_utf16().count() > 255 {
        // BR-055: strict e-mail validation.
        "validators.email_invalid"
    } else if users::email_exists(conn, &email)? {
        "validators.email_requires_login"
    } else {
        return Ok(Some(Submitter::NewAccount { email }));
    };
    violations.push(Violation::new("email", message));
    Ok(None)
}

impl Submitter {
    /// The e-mail of the submitter: the account e-mail of the context user, or the given one.
    pub fn email(&self) -> &str {
        match self {
            Submitter::User { email, .. } | Submitter::NewAccount { email } => email,
        }
    }

    /// The submitter's user id, creating the account (locale `fr` or `en`, `fr` by default).
    pub fn user_id(self, conn: &Connection, ctx: &Ctx, locale: Option<&str>) -> AppResult<String> {
        match self {
            Submitter::User { id, .. } => Ok(id),
            Submitter::NewAccount { email } => {
                let locale = match locale {
                    Some("en") => "en",
                    _ => "fr",
                };
                users::create_for_email(conn, &email, locale, &ctx.now)
            }
        }
    }
}

// ---------------------------------------------------------------------------------------------
// PUB-007: propose an activity on a slot

/// The activity of a proposal: a new one (BR-034: wins over a selected one) or an existing one.
enum ProposedActivity {
    New(String, String, Option<i64>),
    Existing(String),
}

/// `submit_activity_to_slot`: BR-017 + OQ-026 (slot open to proposals), then the form; the
/// submitter owns a new activity (BR-035); BR-033: one proposal per activity, slot and user.
pub fn submit_activity(
    conn: &Connection,
    ctx: &Ctx,
    time_slot_id: &str,
    payload: &Value,
    locale: Option<&str>,
) -> AppResult<ScheduledActivity> {
    let payload = Args::object_param("payload", payload)?;
    let user_id = ctx.user.as_ref().map(|u| u.id.as_str());
    let (_, slot, _) = published_slot(conn, time_slot_id, user_id)?;
    if !slot.can_submit_activity {
        return Err(AppError::conflict(
            "event.error.cannot_submit_activity_to_slot",
        ));
    }
    let mut violations = Vec::new();
    let submitter = submitter(conn, ctx, &payload, &mut violations)?;
    let mut activity = None;
    if let Some(new_args) = payload.optional_object("new_activity")? {
        activity = Some(with_prefix("new_activity.", &mut violations, |local| {
            Ok(ProposedActivity::New(
                required_text(&new_args, "name", local, None)?,
                js_trim(&new_args.optional_string("description")?.unwrap_or_default()).to_string(),
                optional_positive_integer(&new_args, "max_number_of_participants", local)?,
            ))
        })?);
    } else {
        match optional_id(&payload, "activity_id")? {
            None => violations.push(Violation::new(
                "activity_id",
                "validators.activity_required",
            )),
            Some(id) if !selectable_activities(conn, ctx)?.iter().any(|a| a.id == id) => {
                violations.push(Violation::new("activity_id", "validators.not_found"))
            }
            Some(id) => {
                if let Some(Submitter::User { id: user_id, .. }) = &submitter {
                    if exists(
                        conn,
                        "SELECT 1 FROM scheduled_activities
                         WHERE submitted_by_id = ?1 AND activity_id = ?2 AND time_slot_id = ?3",
                        [user_id, &id, &time_slot_id.to_string()],
                    )? {
                        // BR-033 (any state).
                        violations
                            .push(Violation::new("", "event.error.already_submitted_activity"));
                    }
                }
                activity = Some(ProposedActivity::Existing(id));
            }
        }
    }
    collect(violations)?;
    let (Some(submitter), Some(activity)) = (submitter, activity) else {
        return Err(AppError::internal());
    };

    let tx = conn.unchecked_transaction()?;
    let user_id = submitter.user_id(&tx, ctx, locale)?;
    let activity_id = match activity {
        ProposedActivity::New(name, description, max_number_of_participants) => {
            let input = ActivityInput {
                name,
                description,
                max_number_of_participants,
                needed_equipment: Equipment::new(),
                creator_ids: vec![user_id.clone()],
            };
            activities::insert(&tx, &input, &ctx.now)?
        }
        ProposedActivity::Existing(id) => id,
    };
    let id = scheduled_activities::insert(&tx, &activity_id, time_slot_id, &user_id, &ctx.now)?;
    tx.commit()?;
    scheduled_activities::find(conn, &id)
}

// ---------------------------------------------------------------------------------------------
// PUB-006: register as attendee

/// `register_attendee`: BR-019 (registrations open), BR-031 (once per user, dedicated code
/// `already_registered`, Q-03, checked before the form), then the form.
pub fn register_attendee(
    conn: &Connection,
    ctx: &Ctx,
    scheduled_activity_id: &str,
    payload: &Value,
    locale: Option<&str>,
) -> AppResult<Attendee> {
    let payload = Args::object_param("payload", payload)?;
    let (schedule, _, _) = published_schedule(conn, ctx, scheduled_activity_id)?;
    if !schedule.can_be_registered_to {
        return Err(AppError::conflict(
            "event.error.cannot_register_to_activity",
        ));
    }
    if schedule.user_registered {
        return Err(AppError::new(
            ErrorCode::AlreadyRegistered,
            "event.error.already_registered_to_activity",
        ));
    }
    let mut violations = Vec::new();
    let submitter = submitter(conn, ctx, &payload, &mut violations)?;
    let name = required_text(&payload, "name", &mut violations, None)?;
    let number_of_attendees =
        integer_at_least(&payload, "number_of_attendees", 1, &mut violations, Some(1))?;
    collect(violations)?;
    let submitter = submitter.ok_or_else(AppError::internal)?;

    let tx = conn.unchecked_transaction()?;
    let user_id = submitter.user_id(&tx, ctx, locale)?;
    let attendee = attendees::insert(
        &tx,
        scheduled_activity_id,
        &user_id,
        &name,
        number_of_attendees,
    )?;
    tx.commit()?;
    Ok(attendee)
}
