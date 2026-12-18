use crate::db::Db;
use crate::entities::venues::{self, Venue};
use crate::error::AppResult;

/// `copy_venue(venueId, name)` → `Venue`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn copy_venue(db: Db<'_>, venue_id: String, name: Option<String>) -> AppResult<Venue> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let venue = venues::find_editable(&conn, &ctx, &venue_id)?;
    venues::copy(&conn, &ctx, &venue, name.as_deref())
}
