use serde_json::Value;

use crate::db::Db;
use crate::entities::attendees::Attendee;
use crate::entities::public;
use crate::error::AppResult;

/// `register_attendee(scheduledActivityId, payload, locale?)` → `Attendee`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn register_attendee(
    db: Db<'_>,
    scheduled_activity_id: String,
    payload: Value,
    locale: Option<String>,
) -> AppResult<Attendee> {
    let ctx = db.context();
    let conn = db.lock()?;
    public::register_attendee(
        &conn,
        &ctx,
        &scheduled_activity_id,
        &payload,
        locale.as_deref(),
    )
}
