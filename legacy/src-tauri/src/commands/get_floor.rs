use crate::db::Db;
use crate::entities::floors::{self, Floor};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `get_floor(floorId)` → `Floor`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_floor(db: Db<'_>, floor_id: String) -> AppResult<Floor> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    floors::find_granted(&conn, &ctx, Permission::VenueView, &floor_id)
}
