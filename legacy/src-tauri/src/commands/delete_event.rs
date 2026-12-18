use crate::db::Db;
use crate::entities::events;
use crate::error::AppResult;

/// `delete_event(eventId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_event(db: Db<'_>, event_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.admin()?;
    let conn = db.lock()?;
    events::delete(&conn, &ctx, &event_id)
}
