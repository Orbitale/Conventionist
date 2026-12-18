use crate::db::Db;
use crate::entities::rooms;
use crate::error::AppResult;
use crate::models::Ref;
use crate::validation::normalize_id;

/// `list_room_options(floorId?, venueId?)` → `Ref[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_room_options(
    db: Db<'_>,
    floor_id: Option<String>,
    venue_id: Option<String>,
) -> AppResult<Vec<Ref>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    rooms::options(&conn, user, normalize_id(floor_id), normalize_id(venue_id))
}
