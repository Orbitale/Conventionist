use crate::db::Db;
use crate::entities::floors;
use crate::error::AppResult;

/// `delete_floor(floorId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_floor(db: Db<'_>, floor_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.admin()?;
    let conn = db.lock()?;
    floors::delete(&conn, &ctx, &floor_id)
}
