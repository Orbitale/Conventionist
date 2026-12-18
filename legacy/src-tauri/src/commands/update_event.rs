use serde_json::Value;

use crate::db::Db;
use crate::entities::events::{self, Event, EventInput};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `update_event(eventId, payload)` → `Event`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_event(db: Db<'_>, event_id: String, payload: Value) -> AppResult<Event> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let event = events::find_granted(&conn, &ctx, Permission::EventEdit, &event_id)?;
    let input = EventInput::from_payload(&conn, &ctx, &payload, Some(&event.venue_id))?;
    events::update(&conn, &ctx, &event, input)
}
