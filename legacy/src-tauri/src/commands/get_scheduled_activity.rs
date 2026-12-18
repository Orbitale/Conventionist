use crate::db::Db;
use crate::entities::scheduled_activities::{self, ScheduledActivity};
use crate::error::AppResult;

/// `get_scheduled_activity(scheduledActivityId)` → `ScheduledActivity`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_scheduled_activity(
    db: Db<'_>,
    scheduled_activity_id: String,
) -> AppResult<ScheduledActivity> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    scheduled_activities::find_visible(&conn, &ctx, &scheduled_activity_id)
}
