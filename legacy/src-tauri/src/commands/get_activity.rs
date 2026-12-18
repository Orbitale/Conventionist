use crate::db::Db;
use crate::entities::activities::{self, Activity};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `get_activity(activityId)` → `Activity`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_activity(db: Db<'_>, activity_id: String) -> AppResult<Activity> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    activities::find_granted(&conn, &ctx, Permission::ActivityView, &activity_id)
}
