use crate::db::Db;
use crate::entities::booths::{self, Booth};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `get_booth(boothId)` → `Booth`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_booth(db: Db<'_>, booth_id: String) -> AppResult<Booth> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    booths::find_granted(&conn, &ctx, Permission::VenueView, &booth_id)
}
