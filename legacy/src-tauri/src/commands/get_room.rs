use crate::db::Db;
use crate::entities::rooms::{self, Room};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `get_room(roomId)` → `Room`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_room(db: Db<'_>, room_id: String) -> AppResult<Room> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    rooms::find_granted(&conn, &ctx, Permission::VenueView, &room_id)
}
