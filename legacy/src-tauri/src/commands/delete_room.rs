use crate::db::Db;
use crate::entities::rooms;
use crate::error::AppResult;

/// `delete_room(roomId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_room(db: Db<'_>, room_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.admin()?;
    let conn = db.lock()?;
    rooms::delete(&conn, &ctx, &room_id)
}
