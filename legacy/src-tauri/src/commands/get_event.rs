use crate::db::Db;
use crate::entities::events::{self, Event};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `get_event(eventId)` → `Event`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_event(db: Db<'_>, event_id: String) -> AppResult<Event> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    events::find_granted(&conn, &ctx, Permission::EventView, &event_id)
}
