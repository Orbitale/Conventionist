use serde_json::Value;

use crate::db::Db;
use crate::entities::booths::{self, Booth, BoothInput};
use crate::error::AppResult;

/// `create_booth(payload)` → `Booth`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_booth(db: Db<'_>, payload: Value) -> AppResult<Booth> {
    let ctx = db.context();
    ctx.user()?;
    let input = BoothInput::from_payload(&payload)?;
    let conn = db.lock()?;
    booths::create(&conn, &ctx, input)
}
