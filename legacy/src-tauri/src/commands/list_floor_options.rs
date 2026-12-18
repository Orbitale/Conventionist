use crate::db::Db;
use crate::entities::floors;
use crate::error::AppResult;
use crate::models::Ref;
use crate::validation::normalize_id;

/// `list_floor_options(venueId?)` → `Ref[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_floor_options(db: Db<'_>, venue_id: Option<String>) -> AppResult<Vec<Ref>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    floors::options(&conn, user, normalize_id(venue_id))
}
