use crate::db::Db;
use crate::entities::events;
use crate::error::AppResult;
use crate::models::Ref;

/// `list_event_options()` → `Ref[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_event_options(db: Db<'_>) -> AppResult<Vec<Ref>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    events::options(&conn, user)
}
