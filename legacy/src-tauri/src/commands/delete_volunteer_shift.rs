use crate::db::Db;
use crate::entities::volunteer_shifts;
use crate::error::AppResult;

/// `delete_volunteer_shift(shiftId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_volunteer_shift(db: Db<'_>, shift_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let shift = volunteer_shifts::find_managed(&conn, &ctx, &shift_id)?;
    volunteer_shifts::delete(&conn, &shift)
}
