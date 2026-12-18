//! Calendar data of an event (ADM-015..ADM-019): port of `src/lib/backend/commands/calendar.ts`,
//! shaped for @event-calendar `resourceTimelineDay`. Dates are local wall clock (OQ-011).

use std::collections::BTreeSet;

use rusqlite::Connection;
use serde::{Deserialize, Serialize};

use crate::context::Ctx;
use crate::entities::events::{self, Event};
use crate::entities::scheduled_activities::{state_color, STATES};
use crate::entities::users::CurrentUser;
use crate::error::{AppError, AppResult};
use crate::models::{DateTimeString, Id, Ref};
use crate::permissions::{can_change_state, is_granted, Permission};
use crate::sql::{all, db_to_api_datetime};
use crate::validation::js_trim;

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct CalendarResourceProps {
    /// `floor` | `room` | `booth`.
    pub slot_type: String,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct CalendarResource {
    pub id: Id,
    pub title: String,
    /// Floors have rooms, rooms have booths; booths have no `children`.
    #[serde(skip_serializing_if = "Option::is_none", default)]
    pub children: Option<Vec<CalendarResource>>,
    #[serde(rename = "extendedProps")]
    pub extended_props: CalendarResourceProps,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct CalendarEntryProps {
    /// `activity` | `empty_slot`.
    #[serde(rename = "type")]
    pub kind: String,
    pub time_slot_id: Id,
    #[serde(skip_serializing_if = "Option::is_none", default)]
    pub description: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none", default)]
    pub state: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none", default)]
    pub can_be_validated: Option<bool>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct CalendarEntry {
    pub id: Id,
    #[serde(rename = "resourceId")]
    pub resource_id: Id,
    pub title: String,
    pub start: DateTimeString,
    pub end: DateTimeString,
    pub color: String,
    #[serde(rename = "extendedProps")]
    pub extended_props: CalendarEntryProps,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct CalendarData {
    pub event: Event,
    pub events: Vec<Ref>,
    pub resources: Vec<CalendarResource>,
    pub entries: Vec<CalendarEntry>,
    pub hours: Vec<String>,
    pub filter_states: Vec<String>,
    pub can_create_time_slots: bool,
}

/// The `states` parameter of `get_calendar_data`: an array of states, or a comma-separated
/// string (the legacy accepted `filter_state[]=` or `filter_state=a,b`).
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(untagged)]
pub enum StatesFilter {
    List(Vec<String>),
    Csv(String),
}

impl StatesFilter {
    /// The states to show (BR-044), in canonical order: all of them when none is given; an
    /// unknown state is `invalid_params`.
    pub fn states(filter: Option<&StatesFilter>) -> AppResult<Vec<String>> {
        let list: Vec<String> = match filter {
            None => Vec::new(),
            Some(StatesFilter::Csv(s)) => s.split(',').map(str::to_string).collect(),
            Some(StatesFilter::List(list)) => list.clone(),
        };
        let chosen: Vec<&str> = list
            .iter()
            .map(|s| js_trim(s))
            .filter(|s| !s.is_empty())
            .collect();
        if let Some(unknown) = chosen.iter().find(|s| !STATES.contains(s)) {
            return Err(AppError::invalid_params(format!(
                "Invalid argument `states`: unknown state \"{unknown}\""
            )));
        }
        Ok(STATES
            .iter()
            .filter(|s| chosen.is_empty() || chosen.contains(s))
            .map(|s| s.to_string())
            .collect())
    }
}

fn resource(id: String, title: String, slot_type: &str, booth: bool) -> CalendarResource {
    CalendarResource {
        id,
        title,
        children: if booth { None } else { Some(Vec::new()) },
        extended_props: CalendarResourceProps {
            slot_type: slot_type.to_string(),
        },
    }
}

/// Floors → rooms → booths of a venue, in insertion order (legacy collection order).
fn resources(conn: &Connection, venue_id: &str) -> AppResult<Vec<CalendarResource>> {
    type Line = (
        String,
        String,
        Option<String>,
        Option<String>,
        Option<String>,
        Option<String>,
    );
    let lines: Vec<Line> = all(
        conn,
        "SELECT f.id, f.name, r.id, r.name, b.id, b.name
         FROM floors f LEFT JOIN rooms r ON r.floor_id = f.id LEFT JOIN booths b ON b.room_id = r.id
         WHERE f.venue_id = ?1 ORDER BY f.rowid, r.rowid, b.rowid",
        [venue_id],
        |r| {
            Ok((
                r.get(0)?,
                r.get(1)?,
                r.get(2)?,
                r.get(3)?,
                r.get(4)?,
                r.get(5)?,
            ))
        },
    )?;
    let mut floors: Vec<CalendarResource> = Vec::new();
    for (floor_id, floor_name, room_id, room_name, booth_id, booth_name) in lines {
        if floors.last().is_none_or(|f| f.id != floor_id) {
            floors.push(resource(floor_id, floor_name, "floor", false));
        }
        let (Some(rooms), Some(room_id)) =
            (floors.last_mut().and_then(|f| f.children.as_mut()), room_id)
        else {
            continue;
        };
        if rooms.last().is_none_or(|r| r.id != room_id) {
            rooms.push(resource(
                room_id,
                room_name.unwrap_or_default(),
                "room",
                false,
            ));
        }
        if let (Some(booths), Some(booth_id)) =
            (rooms.last_mut().and_then(|r| r.children.as_mut()), booth_id)
        {
            booths.push(resource(
                booth_id,
                booth_name.unwrap_or_default(),
                "booth",
                true,
            ));
        }
    }
    Ok(floors)
}

/// `get_calendar_data`: an unknown event, or one the user cannot see, is `not_found`.
pub fn get(
    conn: &Connection,
    ctx: &Ctx,
    user: &CurrentUser,
    event_id: &str,
    states: Vec<String>,
) -> AppResult<CalendarData> {
    let event = events::find(conn, event_id)?;
    if !is_granted(Some(user), Permission::EventView, Some(&event.subject())) {
        return Err(AppError::not_found());
    }
    let slots = all(
        conn,
        "SELECT id, booth_id, starts_at, ends_at FROM time_slots
         WHERE event_id = ?1 ORDER BY starts_at, rowid",
        [&event.id],
        |r| {
            Ok((
                r.get::<_, String>(0)?,
                r.get::<_, String>(1)?,
                r.get::<_, String>(2)?,
                r.get::<_, String>(3)?,
            ))
        },
    )?;
    // (slot id, schedule id, state, activity name, activity description)
    let schedules = all(
        conn,
        "SELECT sa.time_slot_id, sa.id, sa.state, a.name, COALESCE(a.description, '')
         FROM scheduled_activities sa JOIN activities a ON a.id = sa.activity_id
              JOIN time_slots ts ON ts.id = sa.time_slot_id
         WHERE ts.event_id = ?1 ORDER BY sa.created_at, sa.rowid",
        [&event.id],
        |r| {
            Ok((
                r.get::<_, String>(0)?,
                r.get::<_, String>(1)?,
                r.get::<_, String>(2)?,
                r.get::<_, String>(3)?,
                r.get::<_, String>(4)?,
            ))
        },
    )?;

    let can_validate = is_granted(Some(user), Permission::EventEdit, Some(&event.subject()));
    let mut entries = Vec::new();
    let mut hours = BTreeSet::new();
    for (slot_id, booth_id, starts_at, ends_at) in slots {
        let start = db_to_api_datetime(&starts_at);
        let end = db_to_api_datetime(&ends_at);
        hours.insert(start.get(11..13).unwrap_or_default().to_string());
        let of_slot: Vec<_> = schedules.iter().filter(|s| s.0 == slot_id).collect();
        if of_slot.is_empty() {
            entries.push(CalendarEntry {
                id: slot_id.clone(),
                resource_id: booth_id,
                title: String::new(),
                start,
                end,
                color: "#000".into(),
                extended_props: CalendarEntryProps {
                    kind: "empty_slot".into(),
                    time_slot_id: slot_id,
                    description: None,
                    state: None,
                    can_be_validated: None,
                },
            });
            continue;
        }
        for (_, id, state, name, description) in of_slot {
            if !states.contains(state) {
                continue;
            }
            entries.push(CalendarEntry {
                id: id.clone(),
                resource_id: booth_id.clone(),
                title: name.clone(),
                start: start.clone(),
                end: end.clone(),
                color: state_color(state).to_string(),
                extended_props: CalendarEntryProps {
                    kind: "activity".into(),
                    time_slot_id: slot_id.clone(),
                    description: Some(description.clone()),
                    state: Some(state.clone()),
                    // BR-052.
                    can_be_validated: (can_validate && can_change_state(state)).then_some(true),
                },
            });
        }
    }

    Ok(CalendarData {
        events: events::upcoming(conn, user, &ctx.now)?,
        resources: resources(conn, &event.venue_id)?,
        event,
        entries,
        hours: hours.into_iter().collect(),
        filter_states: states,
        can_create_time_slots: can_validate,
    })
}
