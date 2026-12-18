use serde_json::Value;

use crate::db::Db;
use crate::entities::booths::{self, Booth, BoothInput};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `update_booth(boothId, payload)` → `Booth`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_booth(db: Db<'_>, booth_id: String, payload: Value) -> AppResult<Booth> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let booth = booths::find_granted(&conn, &ctx, Permission::VenueEdit, &booth_id)?;
    let input = BoothInput::from_payload(&payload)?;
    booths::update(&conn, &ctx, &booth, input)
}
