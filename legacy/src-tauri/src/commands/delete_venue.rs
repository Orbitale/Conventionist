use crate::db::Db;
use crate::entities::venues;
use crate::error::AppResult;

/// `delete_venue(venueId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_venue(db: Db<'_>, venue_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.admin()?;
    let conn = db.lock()?;
    venues::delete(&conn, &ctx, &venue_id)
}
