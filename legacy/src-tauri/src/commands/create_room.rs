use serde_json::Value;

use crate::db::Db;
use crate::entities::rooms::{self, Room, RoomInput};
use crate::error::AppResult;
use crate::models::LayoutSaveResult;

/// `create_room(payload)` → `LayoutSaveResult<Room>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_room(db: Db<'_>, payload: Value) -> AppResult<LayoutSaveResult<Room>> {
    let ctx = db.context();
    ctx.user()?;
    let input = RoomInput::from_payload(&payload)?;
    let conn = db.lock()?;
    rooms::create(&conn, &ctx, input)
}
