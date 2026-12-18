use crate::db::Db;
use crate::entities::activities;
use crate::error::AppResult;

/// `delete_activity(activityId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_activity(db: Db<'_>, activity_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.admin()?;
    let conn = db.lock()?;
    activities::delete(&conn, &ctx, &activity_id)
}
