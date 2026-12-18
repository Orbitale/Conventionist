use crate::db::Db;
use crate::entities::booths;
use crate::error::AppResult;

/// `delete_booth(boothId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_booth(db: Db<'_>, booth_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.admin()?;
    let conn = db.lock()?;
    booths::delete(&conn, &ctx, &booth_id)
}
