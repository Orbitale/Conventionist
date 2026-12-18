use crate::db::Db;
use crate::entities::venues::{self, Venue};
use crate::error::AppResult;

/// `get_venue(venueId)` → `Venue`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_venue(db: Db<'_>, venue_id: String) -> AppResult<Venue> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    venues::find_visible(&conn, &ctx, &venue_id)
}
