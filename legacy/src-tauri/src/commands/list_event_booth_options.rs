use crate::db::Db;
use crate::entities::booths::{self, BoothOption};
use crate::error::AppResult;

/// `list_event_booth_options(eventId)` → `BoothOption[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_event_booth_options(db: Db<'_>, event_id: String) -> AppResult<Vec<BoothOption>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    booths::options_of_event(&conn, user, &event_id)
}
