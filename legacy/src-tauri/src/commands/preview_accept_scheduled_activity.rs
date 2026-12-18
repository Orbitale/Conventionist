use crate::db::Db;
use crate::entities::scheduled_activities::{self, ScheduledActivity};
use crate::error::AppResult;

/// `preview_accept_scheduled_activity(scheduledActivityId)` → `ScheduledActivity[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn preview_accept_scheduled_activity(
    db: Db<'_>,
    scheduled_activity_id: String,
) -> AppResult<Vec<ScheduledActivity>> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let schedule = scheduled_activities::find_reviewable(&conn, &ctx, &scheduled_activity_id)?;
    scheduled_activities::rejected_by_accepting(&conn, &schedule)
}
