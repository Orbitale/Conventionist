use crate::db::Db;
use crate::entities::time_slots::{self, TimeSlotOption};
use crate::error::AppResult;
use crate::validation::normalize_id;

/// `list_time_slot_options(eventId?)` → `TimeSlotOption[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_time_slot_options(
    db: Db<'_>,
    event_id: Option<String>,
) -> AppResult<Vec<TimeSlotOption>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    time_slots::options(&conn, user, normalize_id(event_id))
}
