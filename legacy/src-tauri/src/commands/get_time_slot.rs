use crate::db::Db;
use crate::entities::time_slots::{self, TimeSlot};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `get_time_slot(timeSlotId)` → `TimeSlot`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_time_slot(db: Db<'_>, time_slot_id: String) -> AppResult<TimeSlot> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    time_slots::find_granted(&conn, &ctx, Permission::TimeSlotView, &time_slot_id)
}
