use serde_json::Value;

use crate::db::Db;
use crate::entities::floors::{self, Floor, FloorInput};
use crate::error::AppResult;
use crate::models::LayoutSaveResult;

/// `create_floor(payload)` → `LayoutSaveResult<Floor>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_floor(db: Db<'_>, payload: Value) -> AppResult<LayoutSaveResult<Floor>> {
    let ctx = db.context();
    ctx.user()?;
    let input = FloorInput::from_payload(&payload)?;
    let conn = db.lock()?;
    floors::create(&conn, &ctx, input)
}
