use serde_json::Value;

use crate::db::Db;
use crate::entities::events::{self, Event, EventInput};
use crate::error::AppResult;
use crate::permissions::{deny_unless_granted, Permission};

/// `create_event(payload)` → `Event`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_event(db: Db<'_>, payload: Value) -> AppResult<Event> {
    let ctx = db.context();
    ctx.user()?;
    deny_unless_granted(&ctx, Permission::EventCreate, None)?;
    let conn = db.lock()?;
    let input = EventInput::from_payload(&conn, &ctx, &payload, None)?;
    events::create(&conn, &ctx, input)
}
