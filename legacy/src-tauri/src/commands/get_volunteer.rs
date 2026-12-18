use crate::db::Db;
use crate::entities::volunteers::{self, Volunteer};
use crate::error::AppResult;

/// `get_volunteer(volunteerId)` → `Volunteer`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_volunteer(db: Db<'_>, volunteer_id: String) -> AppResult<Volunteer> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteers::find_visible(&conn, &ctx, &volunteer_id)
}
