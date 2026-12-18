use serde_json::Value;

use crate::db::Db;
use crate::entities::floors::{self, Floor, FloorInput};
use crate::error::AppResult;
use crate::models::LayoutSaveResult;
use crate::permissions::Permission;

/// `update_floor(floorId, payload)` → `LayoutSaveResult<Floor>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_floor(
    db: Db<'_>,
    floor_id: String,
    payload: Value,
) -> AppResult<LayoutSaveResult<Floor>> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let floor = floors::find_granted(&conn, &ctx, Permission::VenueEdit, &floor_id)?;
    let input = FloorInput::from_payload(&payload)?;
    floors::update(&conn, &floor, input)
}
