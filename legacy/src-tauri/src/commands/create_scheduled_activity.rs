use serde_json::Value;

use crate::db::Db;
use crate::entities::scheduled_activities::{self, ScheduledActivity, ScheduledActivityInput};
use crate::error::AppResult;

/// `create_scheduled_activity(payload)` → `ScheduledActivity`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_scheduled_activity(db: Db<'_>, payload: Value) -> AppResult<ScheduledActivity> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    let input = ScheduledActivityInput::from_payload(&conn, &ctx, &payload)?;
    scheduled_activities::create(&conn, &ctx, user, input)
}
