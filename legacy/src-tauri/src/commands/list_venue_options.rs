use crate::db::Db;
use crate::entities::venues;
use crate::error::AppResult;
use crate::models::Ref;

/// `list_venue_options()` → `Ref[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_venue_options(db: Db<'_>) -> AppResult<Vec<Ref>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    venues::options(&conn, user)
}
