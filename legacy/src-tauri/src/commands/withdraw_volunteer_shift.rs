use crate::db::Db;
use crate::entities::volunteer_public;
use crate::error::AppResult;

/// `withdraw_volunteer_shift(assignmentId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn withdraw_volunteer_shift(db: Db<'_>, assignment_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteer_public::withdraw_shift(&conn, &ctx, &assignment_id)
}
