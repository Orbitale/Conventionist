use serde_json::Value;

use crate::db::Db;
use crate::entities::activities::{self, Activity, ActivityInput};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `update_activity(activityId, payload)` → `Activity`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_activity(db: Db<'_>, activity_id: String, payload: Value) -> AppResult<Activity> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    let activity = activities::find_granted(&conn, &ctx, Permission::ActivityEdit, &activity_id)?;
    let input = ActivityInput::from_payload(&conn, user, &payload)?;
    activities::update(&conn, &ctx, &activity, input)
}
