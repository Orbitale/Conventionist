use serde_json::Value;

use crate::db::Db;
use crate::entities::rooms::{self, Room, RoomInput};
use crate::error::AppResult;
use crate::models::LayoutSaveResult;
use crate::permissions::Permission;

/// `update_room(roomId, payload)` → `LayoutSaveResult<Room>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_room(
    db: Db<'_>,
    room_id: String,
    payload: Value,
) -> AppResult<LayoutSaveResult<Room>> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let room = rooms::find_granted(&conn, &ctx, Permission::VenueEdit, &room_id)?;
    let input = RoomInput::from_payload(&payload)?;
    rooms::update(&conn, &room, input)
}
