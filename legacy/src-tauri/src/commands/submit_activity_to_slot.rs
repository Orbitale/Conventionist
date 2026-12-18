use serde_json::Value;

use crate::db::Db;
use crate::entities::public;
use crate::entities::scheduled_activities::ScheduledActivity;
use crate::error::AppResult;

/// `submit_activity_to_slot(timeSlotId, payload, locale?)` → `ScheduledActivity`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn submit_activity_to_slot(
    db: Db<'_>,
    time_slot_id: String,
    payload: Value,
    locale: Option<String>,
) -> AppResult<ScheduledActivity> {
    let ctx = db.context();
    let conn = db.lock()?;
    public::submit_activity(&conn, &ctx, &time_slot_id, &payload, locale.as_deref())
}
