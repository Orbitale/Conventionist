use crate::db::Db;
use crate::entities::booths::{self, BoothOption};
use crate::error::AppResult;
use crate::validation::normalize_id;

/// `list_booth_options(venueId?)` → `BoothOption[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_booth_options(db: Db<'_>, venue_id: Option<String>) -> AppResult<Vec<BoothOption>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    booths::options(&conn, user, normalize_id(venue_id))
}
